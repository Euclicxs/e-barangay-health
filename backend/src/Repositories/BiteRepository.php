<?php
declare(strict_types=1);

namespace EBH\Repositories;

use Rbac;
use Response;
use Audit;

final class BiteRepository extends BaseRepository
{
    private function baseSelect(): string
    {
        return 'SELECT b.*, p.patient_code, p.full_name, p.contact, p.address, p.sex,
                       pk.purok_key, pk.name AS purok_name,
                       u.first_name AS ref_first, u.middle_initial AS ref_mi, u.last_name AS ref_last
                FROM animal_bite_cases b
                JOIN patients p ON p.id = b.patient_id
                JOIN puroks pk ON pk.id = b.purok_id
                LEFT JOIN users u ON u.id = b.referred_by_user_id';
    }

    private function attachDoses(array $rows): array
    {
        if ($rows === []) {
            return $rows;
        }
        $ids = array_map(static fn ($r) => (int) $r['id'], $rows);
        $in = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare("SELECT * FROM pep_doses WHERE animal_bite_id IN ($in) ORDER BY FIELD(dose_code,'D0','D3','D7','D28')");
        $stmt->execute($ids);
        $grouped = [];
        foreach ($stmt->fetchAll() as $dose) {
            $grouped[(int) $dose['animal_bite_id']][] = $dose;
        }
        foreach ($rows as &$row) {
            $doses = $grouped[(int) $row['id']] ?? [];
            $administered = array_filter($doses, static fn ($d) => $d['administered_date'] !== null);
            $today = date('Y-m-d');
            $followUp = 'pending follow-up';
            if (in_array((string) $row['case_status'], ['Complete', 'Completed'], true)) {
                $followUp = 'completed';
            } elseif ($row['next_pep_date'] !== null && $row['next_pep_date'] < $today) {
                $followUp = 'overdue follow-up';
            } elseif ($row['next_pep_date'] !== null && $row['next_pep_date'] === $today) {
                $followUp = 'due follow-up';
            } elseif (count($administered) >= 4) {
                $followUp = 'completed';
            }
            $row['pep_follow_up_status'] = $followUp;
            $row['doses'] = array_map(static fn ($d) => $d['dose_code'], $doses);
            $row['pep_doses'] = $doses;
            $row['referred_by_name'] = $row['ref_first']
                ? trim($row['ref_first'] . ' ' . ($row['ref_mi'] ? $row['ref_mi'] . '. ' : '') . $row['ref_last'])
                : null;
            unset($row['ref_first'], $row['ref_mi'], $row['ref_last']);
        }
        return $rows;
    }

    public function list(array $user, array $q): array
    {
        [$page, $perPage, $offset] = $this->pagination($q);
        [$scope, $params] = Rbac::scopeClause($user, 'b.purok_id');
        $where = ['b.deleted_at IS NULL', $scope];
        if (!empty($q['purok_id'])) {
            $where[] = 'b.purok_id = ?';
            $params[] = (int) $q['purok_id'];
        }
        if (!empty($q['status'])) {
            $where[] = 'b.case_status = ?';
            $params[] = $q['status'];
        }
        if (!empty($q['q'])) {
            $where[] = '(p.full_name LIKE ? OR p.patient_code LIKE ?)';
            $like = '%' . $q['q'] . '%';
            $params[] = $like;
            $params[] = $like;
        }
        $sqlWhere = implode(' AND ', $where);
        $count = $this->pdo->prepare("SELECT COUNT(*) FROM animal_bite_cases b JOIN patients p ON p.id = b.patient_id WHERE $sqlWhere");
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        $sql = $this->baseSelect() . " WHERE $sqlWhere ORDER BY b.bite_date DESC, b.id DESC LIMIT $perPage OFFSET $offset";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return [$this->attachDoses($stmt->fetchAll()), $this->meta($total, $page, $perPage)];
    }

    public function get(array $user, int $id): array
    {
        $stmt = $this->pdo->prepare($this->baseSelect() . ' WHERE b.id = ? AND b.deleted_at IS NULL LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            $this->deleted();
        }
        $this->assertScoped($user, (int) $row['purok_id']);
        return $this->attachDoses([$row])[0];
    }

    private function resolveReferrer(array $data): ?int
    {
        $id = (int) $this->val($data, ['referred_by_user_id'], 0);
        if ($id > 0) {
            return $id;
        }
        $name = trim((string) $this->val($data, ['referredBy', 'referred_by'], ''));
        if ($name === '') {
            return null;
        }
        $stmt = $this->pdo->prepare(
            "SELECT id FROM users WHERE deleted_at IS NULL AND
             CONCAT_WS(' ', first_name, NULLIF(CONCAT(middle_initial, '.'), '.'), last_name) = ? LIMIT 1"
        );
        $stmt->execute([$name]);
        $found = $stmt->fetchColumn();
        return $found ? (int) $found : null;
    }

    private function syncDoses(int $biteId, array $doses, ?int $userId): void
    {
        foreach ($doses as $dose) {
            $code = is_array($dose) ? ($dose['dose_code'] ?? $dose['code'] ?? '') : $dose;
            if (!in_array($code, ['D0', 'D3', 'D7', 'D28'], true)) {
                continue;
            }
            $administered = is_array($dose) ? $this->nullableDate($dose['administered_date'] ?? null) : null;
            $stmt = $this->pdo->prepare(
                'INSERT INTO pep_doses (animal_bite_id, dose_code, administered_date, administered_by)
                 VALUES (?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE administered_date = VALUES(administered_date),
                                         administered_by = VALUES(administered_by)'
            );
            $stmt->execute([$biteId, $code, $administered, $administered ? $userId : null]);
        }
    }

    public function create(array $user, array $data): array
    {
        $purokId = $this->purokIdFromPayload($data, $user);
        foreach (['bite_date', 'biteDate', 'next_pep_date', 'nextPepDate'] as $field) {
            if (array_key_exists($field, $data)) {
                $this->requireValidDate($data, [$field], $field);
            }
        }
        $this->requireValidRange($data, ['age_years', 'age'], 'age', 0, 150);
        $status = (string) $this->val($data, ['case_status', 'pepStatus'], 'On-going');
        if (!in_array($status, ['Referred', 'Due', 'On-going', 'Complete'], true)) {
            Response::validation(['case_status' => 'Invalid animal-bite case status.']);
        }
        $this->pdo->beginTransaction();
        try {
            $patientId = $this->createPatient($data, $purokId, 'AnimalBite');
            $stmt = $this->pdo->prepare(
                'INSERT INTO animal_bite_cases (patient_id, purok_id, bite_date, age_years, animal_type, animal_status,
                                                animal_vaccinated, exposure_category, wound_care, rig_administered,
                                                next_pep_date, case_status, referred_to, reason_for_referral,
                                                referred_by_user_id, created_by, updated_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $patientId,
                $purokId,
                $this->nullableDate($this->val($data, ['bite_date', 'biteDate'])),
                $this->nullableNumber($this->val($data, ['age_years', 'age'])),
                $this->val($data, ['animal_type', 'animal']),
                $this->val($data, ['animal_status', 'animalStatus']),
                $this->bool($this->val($data, ['animal_vaccinated', 'animalVaccinated'], false)),
                $this->val($data, ['exposure_category', 'category']),
                $this->val($data, ['wound_care', 'woundCare']),
                $this->bool($this->val($data, ['rig_administered', 'rig'], false)),
                $this->nullableDate($this->val($data, ['next_pep_date', 'nextPepDate'])),
                (string) $this->val($data, ['case_status', 'pepStatus'], 'On-going'),
                $this->val($data, ['referred_to', 'referredTo']),
                $this->val($data, ['reason_for_referral', 'reasonForReferral']),
                $this->resolveReferrer($data),
                (int) $user['id'],
                (int) $user['id'],
            ]);
            $biteId = (int) $this->pdo->lastInsertId();
            if (!empty($data['doses']) && is_array($data['doses'])) {
                $this->syncDoses($biteId, $data['doses'], (int) $user['id']);
            }
            $this->pdo->commit();
            Audit::log((int) $user['id'], 'create', 'animal_bite_cases', $biteId, null, $data);
            return $this->get($user, $biteId);
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function update(array $user, int $id, array $data): array
    {
        $row = $this->get($user, $id);
        foreach (['bite_date', 'biteDate', 'next_pep_date', 'nextPepDate'] as $field) {
            if (array_key_exists($field, $data)) {
                $this->requireValidDate($data, [$field], $field);
            }
        }
        if (array_key_exists('case_status', $data) || array_key_exists('pepStatus', $data)) {
            $status = (string) $this->val($data, ['case_status', 'pepStatus']);
            if (!in_array($status, ['Referred', 'Due', 'On-going', 'Complete'], true)) {
                Response::validation(['case_status' => 'Invalid animal-bite case status.']);
            }
        }
        $this->pdo->beginTransaction();
        try {
            $purokId = null;
            if (array_key_exists('purok_id', $data) || array_key_exists('purok_key', $data) || array_key_exists('purokKey', $data)) {
                $purokId = $this->purokIdFromPayload($data, $user);
            }
            $this->updatePatient((int) $row['patient_id'], $data, $purokId);

            $fields = [];
            $params = [];
            $map = [
                'bite_date' => ['bite_date', 'biteDate', 'nullableDate'],
                'age_years' => ['age_years', 'age', 'nullableNumber'],
                'animal_type' => ['animal_type', 'animal', 'raw'],
                'animal_status' => ['animal_status', 'animalStatus', 'raw'],
                'animal_vaccinated' => ['animal_vaccinated', 'animalVaccinated', 'bool'],
                'exposure_category' => ['exposure_category', 'category', 'raw'],
                'wound_care' => ['wound_care', 'woundCare', 'raw'],
                'rig_administered' => ['rig_administered', 'rig', 'bool'],
                'next_pep_date' => ['next_pep_date', 'nextPepDate', 'nullableDate'],
                'case_status' => ['case_status', 'pepStatus', 'raw'],
                'referred_to' => ['referred_to', 'referredTo', 'raw'],
                'reason_for_referral' => ['reason_for_referral', 'reasonForReferral', 'raw'],
            ];
            foreach ($map as $column => [$keyA, $keyB, $kind]) {
                if (array_key_exists($keyA, $data) || array_key_exists($keyB, $data)) {
                    $v = $this->val($data, [$keyA, $keyB]);
                    $fields[] = "$column = ?";
                    $params[] = match ($kind) {
                        'nullableDate' => $this->nullableDate($v),
                        'nullableNumber' => $this->nullableNumber($v),
                        'bool' => $this->bool($v),
                        default => $v,
                    };
                }
            }
            if (array_key_exists('referredBy', $data) || array_key_exists('referred_by', $data) || array_key_exists('referred_by_user_id', $data)) {
                $fields[] = 'referred_by_user_id = ?';
                $params[] = $this->resolveReferrer($data);
            }
            if ($purokId !== null) {
                $fields[] = 'purok_id = ?';
                $params[] = $purokId;
            }
            if ($fields !== []) {
                $fields[] = 'updated_by = ?';
                $params[] = (int) $user['id'];
                $params[] = $id;
                $stmt = $this->pdo->prepare('UPDATE animal_bite_cases SET ' . implode(', ', $fields) . ' WHERE id = ?');
                $stmt->execute($params);
            }
            if (!empty($data['doses']) && is_array($data['doses'])) {
                $this->syncDoses($id, $data['doses'], (int) $user['id']);
            }
            $this->pdo->commit();
            Audit::log((int) $user['id'], 'update', 'animal_bite_cases', $id, $row, $data);
            return $this->get($user, $id);
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function delete(array $user, int $id): void
    {
        $row = $this->get($user, $id);
        $this->pdo->prepare('UPDATE animal_bite_cases SET deleted_at = NOW(), updated_by = ? WHERE id = ?')
            ->execute([(int) $user['id'], $id]);
        Audit::log((int) $user['id'], 'delete', 'animal_bite_cases', $id, $row, null);
    }

    public function listDoses(array $user, int $biteId): array
    {
        $this->get($user, $biteId);
        $stmt = $this->pdo->prepare(
            "SELECT * FROM pep_doses WHERE animal_bite_id = ? ORDER BY FIELD(dose_code,'D0','D3','D7','D28')"
        );
        $stmt->execute([$biteId]);
        return $stmt->fetchAll();
    }

    public function addDose(array $user, int $biteId, array $data): array
    {
        $this->get($user, $biteId);
        $code = (string) $this->val($data, ['dose_code', 'code'], '');
        if (!in_array($code, ['D0', 'D3', 'D7', 'D28'], true)) {
            Response::validation(['dose_code' => 'Dose must be one of D0, D3, D7, D28.']);
        }
        $administered = $this->nullableDate($this->val($data, ['administered_date', 'date']));
        foreach (['administered_date', 'date'] as $field) {
            if (array_key_exists($field, $data) && $data[$field] !== null && $data[$field] !== ''
                && $this->nullableDate($data[$field]) === null) {
                Response::validation([$field => 'Must be a valid date (YYYY-MM-DD).']);
            }
        }
        $stmt = $this->pdo->prepare(
            'INSERT INTO pep_doses (animal_bite_id, dose_code, administered_date, administered_by)
             VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE administered_date = VALUES(administered_date),
                                     administered_by = VALUES(administered_by)'
        );
        $stmt->execute([$biteId, $code, $administered, $administered ? (int) $user['id'] : null]);
        Audit::log((int) $user['id'], 'create', 'pep_doses', $biteId, null, $data);
        return $this->get($user, $biteId);
    }
}

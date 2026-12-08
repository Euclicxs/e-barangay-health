<?php
declare(strict_types=1);

namespace EBH\Repositories;

use Rbac;
use Response;
use Audit;

final class ChildRepository extends BaseRepository
{
    private function baseSelect(): string
    {
        return 'SELECT c.*, p.patient_code, p.full_name, p.contact AS patient_contact,
                       gp.full_name AS guardian_name, pk.purok_key, pk.name AS purok_name
                FROM children c
                JOIN patients p ON p.id = c.patient_id
                LEFT JOIN patients gp ON gp.id = c.guardian_patient_id
                JOIN puroks pk ON pk.id = c.purok_id';
    }

    private function attachImmunizations(array $rows): array
    {
        if ($rows === []) {
            return $rows;
        }
        $ids = array_map(static fn ($r) => (int) $r['id'], $rows);
        $in = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT * FROM immunization_records WHERE child_id IN ($in) ORDER BY vaccine ASC, dose ASC"
        );
        $stmt->execute($ids);
        $grouped = [];
        foreach ($stmt->fetchAll() as $imm) {
            $grouped[(int) $imm['child_id']][] = $imm;
        }
        foreach ($rows as &$row) {
            $imm = $grouped[(int) $row['id']] ?? [];
            $today = date('Y-m-d');
            foreach ($imm as &$record) {
                if (($record['status'] ?? '') === 'administered' || $record['administered_date'] !== null) {
                    $record['monitoring_status'] = 'completed';
                } elseif ($record['scheduled_date'] !== null && $record['scheduled_date'] < $today) {
                    $record['monitoring_status'] = 'overdue';
                } elseif ($record['scheduled_date'] !== null && $record['scheduled_date'] === $today) {
                    $record['monitoring_status'] = 'due';
                } elseif ($record['status'] === 'scheduled') {
                    $record['monitoring_status'] = 'scheduled';
                } else {
                    $record['monitoring_status'] = 'scheduled';
                }
            }
            unset($record);
            $row['immunizations'] = $imm;
            $row['vaccines'] = array_values(array_unique(array_map(static fn ($i) => $i['vaccine'], $imm)));
        }
        return $rows;
    }

    public function list(array $user, array $q): array
    {
        [$page, $perPage, $offset] = $this->pagination($q);
        [$scope, $params] = Rbac::scopeClause($user, 'c.purok_id');
        $where = ['c.deleted_at IS NULL', $scope];

        if (!empty($q['purok_id'])) {
            $where[] = 'c.purok_id = ?';
            $params[] = (int) $q['purok_id'];
        }
        if (!empty($q['q'])) {
            $where[] = '(p.full_name LIKE ? OR p.patient_code LIKE ?)';
            $like = '%' . $q['q'] . '%';
            $params[] = $like;
            $params[] = $like;
        }
        $sqlWhere = implode(' AND ', $where);

        $count = $this->pdo->prepare("SELECT COUNT(*) FROM children c JOIN patients p ON p.id = c.patient_id WHERE $sqlWhere");
        $count->execute($params);
        $total = (int) $count->fetchColumn();

        $sql = $this->baseSelect() . " WHERE $sqlWhere ORDER BY p.full_name ASC LIMIT $perPage OFFSET $offset";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $this->attachImmunizations($stmt->fetchAll());
        return [$rows, $this->meta($total, $page, $perPage)];
    }

    public function get(array $user, int $id): array
    {
        $stmt = $this->pdo->prepare($this->baseSelect() . ' WHERE c.id = ? AND c.deleted_at IS NULL LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            $this->deleted();
        }
        $this->assertScoped($user, (int) $row['purok_id']);
        return $this->attachImmunizations([$row])[0];
    }

    private function syncVaccines(int $childId, array $vaccines, ?int $userId): void
    {
        foreach ($vaccines as $v) {
            if (is_array($v)) {
                $name = (string) ($v['vaccine'] ?? $v['name'] ?? '');
                $date = $this->nullableDate($v['administered_date'] ?? $v['date'] ?? null);
                $scheduled = $this->nullableDate($v['scheduled_date'] ?? null);
                if (array_key_exists('administered_date', $v) && $date === null && ($v['administered_date'] !== null && $v['administered_date'] !== '')) {
                    Response::validation(['administered_date' => 'Administered date must be valid (YYYY-MM-DD).']);
                }
                if (array_key_exists('scheduled_date', $v) && $scheduled === null && ($v['scheduled_date'] !== null && $v['scheduled_date'] !== '')) {
                    Response::validation(['scheduled_date' => 'Scheduled date must be valid (YYYY-MM-DD).']);
                }
                $dose = (int) ($v['dose'] ?? 1);
            } else {
                $name = (string) $v;
                $date = null;
                $scheduled = null;
                $dose = 1;
            }
            $name = trim($name);
            if ($name === '') {
                continue;
            }
            $stmt = $this->pdo->prepare(
                'INSERT INTO immunization_records (child_id, vaccine, dose, scheduled_date, administered_date, status, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE administered_date = VALUES(administered_date),
                                         scheduled_date = VALUES(scheduled_date),
                                         status = VALUES(status)'
            );
            $stmt->execute([$childId, $name, $dose, $scheduled, $date, $date ? 'administered' : 'scheduled', $userId]);
        }
    }

    public function create(array $user, array $data): array
    {
        $purokId = $this->purokIdFromPayload($data, $user);
        foreach (['birth_date', 'birthDate', 'last_visit_date', 'lastVisitDate', 'next_visit_date', 'nextVisitDate'] as $field) {
            if (array_key_exists($field, $data)) {
                $this->requireValidDate($data, [$field], $field);
            }
        }
        $this->requireValidRange($data, ['weight_kg', 'weight'], 'weight', 0.1, 300);
        $this->requireValidRange($data, ['height_cm', 'height'], 'height', 20, 250);
        $this->requireValidRange($data, ['temperature_c', 'temp'], 'temperature', 25, 45);
        $this->pdo->beginTransaction();
        try {
            $patientId = $this->createPatient($data, $purokId, 'Child');

            $guardianId = (int) $this->val($data, ['guardian_patient_id'], 0) ?: null;
            if (!$guardianId) {
                $guardianName = (string) $this->val($data, ['guardian_name', 'guardianName', 'motherGuardian'], '');
                if ($guardianName !== '') {
                    $guardianId = $this->findGuardianByName($guardianName);
                }
            }
            if ($guardianId) {
                $guardian = $this->findPatient($guardianId);
                if (!$guardian || $guardian['patient_type'] !== 'Mother') {
                    Response::validation(['guardian_patient_id' => 'Guardian must be an existing mother record.']);
                }
            }

            $stmt = $this->pdo->prepare(
                'INSERT INTO children (patient_id, guardian_patient_id, purok_id, birth_date, sex, address, contact,
                                       last_visit_date, next_visit_date, weight_kg, height_cm, temperature_c,
                                       respiratory_rate, muac_cm, created_by, updated_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $patientId,
                $guardianId,
                $purokId,
                $this->nullableDate($this->val($data, ['birth_date', 'birthDate'])),
                $this->sex($this->val($data, ['sex'])),
                $this->val($data, ['address']),
                $this->val($data, ['contact']),
                $this->nullableDate($this->val($data, ['last_visit_date', 'lastVisitDate'])),
                $this->nullableDate($this->val($data, ['next_visit_date', 'nextVisitDate'])),
                $this->nullableNumber($this->val($data, ['weight_kg', 'weight'])),
                $this->nullableNumber($this->val($data, ['height_cm', 'height'])),
                $this->nullableNumber($this->val($data, ['temperature_c', 'temp'])),
                $this->nullableNumber($this->val($data, ['respiratory_rate', 'rr'])),
                $this->nullableNumber($this->val($data, ['muac_cm', 'muac'])),
                (int) $user['id'],
                (int) $user['id'],
            ]);
            $childId = (int) $this->pdo->lastInsertId();
            if (!empty($data['vaccines']) && is_array($data['vaccines'])) {
                $this->syncVaccines($childId, $data['vaccines'], (int) $user['id']);
            }
            $this->pdo->commit();
            Audit::log((int) $user['id'], 'create', 'children', $childId, null, $data);
            return $this->get($user, $childId);
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function update(array $user, int $id, array $data): array
    {
        $row = $this->get($user, $id);
        foreach (['birth_date', 'birthDate', 'last_visit_date', 'lastVisitDate', 'next_visit_date', 'nextVisitDate'] as $field) {
            if (array_key_exists($field, $data)) {
                $this->requireValidDate($data, [$field], $field);
            }
        }
        $this->requireValidRange($data, ['weight_kg', 'weight'], 'weight', 0.1, 300);
        $this->requireValidRange($data, ['height_cm', 'height'], 'height', 20, 250);
        $this->requireValidRange($data, ['temperature_c', 'temp'], 'temperature', 25, 45);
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
                'birth_date' => ['birth_date', 'birthDate', 'nullableDate'],
                'sex' => ['sex', 'sex', 'sex'],
                'address' => ['address', 'address', 'raw'],
                'contact' => ['contact', 'contact', 'raw'],
                'last_visit_date' => ['last_visit_date', 'lastVisitDate', 'nullableDate'],
                'next_visit_date' => ['next_visit_date', 'nextVisitDate', 'nullableDate'],
                'weight_kg' => ['weight_kg', 'weight', 'nullableNumber'],
                'height_cm' => ['height_cm', 'height', 'nullableNumber'],
                'temperature_c' => ['temperature_c', 'temp', 'nullableNumber'],
                'respiratory_rate' => ['respiratory_rate', 'rr', 'nullableNumber'],
                'muac_cm' => ['muac_cm', 'muac', 'nullableNumber'],
            ];
            foreach ($map as $column => [$keyA, $keyB, $kind]) {
                if (array_key_exists($keyA, $data) || array_key_exists($keyB, $data)) {
                    $v = $this->val($data, [$keyA, $keyB]);
                    $fields[] = "$column = ?";
                    $params[] = match ($kind) {
                        'nullableDate' => $this->nullableDate($v),
                        'nullableNumber' => $this->nullableNumber($v),
                        'sex' => $this->sex($v),
                        default => $v,
                    };
                }
            }
            if ($purokId !== null) {
                $fields[] = 'purok_id = ?';
                $params[] = $purokId;
            }
            if (!empty($fields)) {
                $fields[] = 'updated_by = ?';
                $params[] = (int) $user['id'];
                $params[] = $id;
                $stmt = $this->pdo->prepare('UPDATE children SET ' . implode(', ', $fields) . ' WHERE id = ?');
                $stmt->execute($params);
            }
            if (array_key_exists('vaccines', $data) && is_array($data['vaccines'])) {
                $this->syncVaccines($id, $data['vaccines'], (int) $user['id']);
            }
            $this->pdo->commit();
            Audit::log((int) $user['id'], 'update', 'children', $id, $row, $data);
            return $this->get($user, $id);
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function delete(array $user, int $id): void
    {
        $row = $this->get($user, $id);
        $this->pdo->prepare('UPDATE children SET deleted_at = NOW(), updated_by = ? WHERE id = ?')
            ->execute([(int) $user['id'], $id]);
        Audit::log((int) $user['id'], 'delete', 'children', $id, $row, null);
    }

    public function addImmunization(array $user, int $childId, array $data): array
    {
        $child = $this->get($user, $childId);
        $name = trim((string) $this->val($data, ['vaccine', 'name'], ''));
        if ($name === '') {
            Response::validation(['vaccine' => 'Vaccine is required.']);
        }
        $dose = (int) $this->val($data, ['dose'], 1);
        if ($dose < 1 || $dose > 20) {
            Response::validation(['dose' => 'Dose must be between 1 and 20.']);
        }
        $scheduled = $this->nullableDate($this->val($data, ['scheduled_date']));
        $administered = $this->nullableDate($this->val($data, ['administered_date', 'date']));
        foreach (['scheduled_date', 'administered_date', 'date'] as $field) {
            if (array_key_exists($field, $data) && $data[$field] !== null && $data[$field] !== '' && $this->nullableDate($data[$field]) === null) {
                Response::validation([$field => 'Must be a valid date (YYYY-MM-DD).']);
            }
        }
        $status = (string) $this->val($data, ['status'], $administered ? 'administered' : 'scheduled');
        if (!in_array($status, ['scheduled', 'administered', 'missed'], true)) {
            Response::validation(['status' => 'Status must be scheduled, administered, or missed.']);
        }
        $stmt = $this->pdo->prepare(
            'INSERT INTO immunization_records (child_id, vaccine, dose, scheduled_date, administered_date, status, notes, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE scheduled_date = VALUES(scheduled_date),
                                     administered_date = VALUES(administered_date),
                                     status = VALUES(status), notes = VALUES(notes)'
        );
        $stmt->execute([
            $childId,
            $name,
            $dose,
            $scheduled,
            $administered,
            $status,
            $this->val($data, ['notes']),
            (int) $user['id'],
        ]);
        Audit::log((int) $user['id'], 'create', 'immunization_records', (int) $this->pdo->lastInsertId(), null, $data);
        return $this->get($user, $childId);
    }
}

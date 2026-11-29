<?php
declare(strict_types=1);

namespace EBH\Repositories;

use Rbac;
use Response;
use Audit;

final class MaternalRepository extends BaseRepository
{
    private function baseSelect(): string
    {
        return 'SELECT m.*, p.patient_code, p.full_name, p.birth_date, p.address, p.contact,
                       pk.purok_key, pk.name AS purok_name
                FROM maternal_records m
                JOIN patients p ON p.id = m.patient_id
                JOIN puroks pk ON pk.id = m.purok_id';
    }

    private function attachLatestVisits(array $rows): array
    {
        if ($rows === []) {
            return $rows;
        }
        $ids = array_map(static fn ($r) => (int) $r['id'], $rows);
        $in = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT * FROM prenatal_visits WHERE maternal_record_id IN ($in)
             ORDER BY visit_date DESC, id DESC"
        );
        $stmt->execute($ids);
        $grouped = [];
        foreach ($stmt->fetchAll() as $visit) {
            $grouped[(int) $visit['maternal_record_id']][] = $visit;
        }
        foreach ($rows as &$row) {
            $visits = $grouped[(int) $row['id']] ?? [];
            $latest = $visits[0] ?? null;
            $today = date('Y-m-d');
            $nextVisit = $row['next_visit_date'];
            if (in_array((string) $row['status'], ['completed', 'Completed', 'complete', 'Complete'], true)) {
                $row['follow_up_status'] = 'completed';
            } elseif ($nextVisit !== null && $nextVisit < $today) {
                $row['follow_up_status'] = 'overdue';
            } elseif ($nextVisit !== null && $nextVisit === $today) {
                $row['follow_up_status'] = 'due';
            } elseif ($nextVisit !== null) {
                $row['follow_up_status'] = 'scheduled';
            } else {
                $row['follow_up_status'] = 'scheduled';
            }
            $row['visits'] = $visits;
            $row['latest_visit'] = $latest;
            $row['bp_systolic'] = $latest['bp_systolic'] ?? null;
            $row['bp_diastolic'] = $latest['bp_diastolic'] ?? null;
            $row['blood_pressure'] = ($latest && $latest['bp_systolic'] !== null && $latest['bp_diastolic'] !== null)
                ? $latest['bp_systolic'] . '/' . $latest['bp_diastolic']
                : null;
            $row['pulse_rate'] = $latest['pulse_rate'] ?? null;
            $row['temperature_c'] = $latest['temperature_c'] ?? null;
            $row['tt_dose'] = $latest['tt_dose'] ?? null;
            $row['iron'] = isset($latest['iron']) ? (int) $latest['iron'] : 0;
        }
        return $rows;
    }

    public function list(array $user, array $q): array
    {
        [$page, $perPage, $offset] = $this->pagination($q);
        [$scope, $params] = Rbac::scopeClause($user, 'm.purok_id');
        $where = ['m.deleted_at IS NULL', $scope];
        if (!empty($q['purok_id'])) {
            $where[] = 'm.purok_id = ?';
            $params[] = (int) $q['purok_id'];
        }
        if (!empty($q['q'])) {
            $where[] = '(p.full_name LIKE ? OR m.maternal_code LIKE ?)';
            $like = '%' . $q['q'] . '%';
            $params[] = $like;
            $params[] = $like;
        }
        $sqlWhere = implode(' AND ', $where);
        $count = $this->pdo->prepare("SELECT COUNT(*) FROM maternal_records m JOIN patients p ON p.id = m.patient_id WHERE $sqlWhere");
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        $sql = $this->baseSelect() . " WHERE $sqlWhere ORDER BY p.full_name ASC LIMIT $perPage OFFSET $offset";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return [$this->attachLatestVisits($stmt->fetchAll()), $this->meta($total, $page, $perPage)];
    }

    public function get(array $user, int $id): array
    {
        $stmt = $this->pdo->prepare($this->baseSelect() . ' WHERE m.id = ? AND m.deleted_at IS NULL LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            $this->deleted();
        }
        $this->assertScoped($user, (int) $row['purok_id']);
        return $this->attachLatestVisits([$row])[0];
    }

    private function bpParts(array $data): array
    {
        $sys = $this->val($data, ['bp_systolic', 'systolic']);
        $dia = $this->val($data, ['bp_diastolic', 'diastolic']);
        $bp = (string) $this->val($data, ['bp', 'blood_pressure'], '');
        if (($sys === null || $dia === null) && preg_match('#^\s*(\d{2,3})\s*/\s*(\d{2,3})\s*$#', $bp, $m)) {
            $sys = (int) $m[1];
            $dia = (int) $m[2];
        }
        return [$sys === null || $sys === '' ? null : (int) $sys, $dia === null || $dia === '' ? null : (int) $dia];
    }

    private function insertVisit(int $maternalId, array $data, int $userId, ?int $patientId = null): int
    {
        [$sys, $dia] = $this->bpParts($data);
        $stmt = $this->pdo->prepare(
            'INSERT INTO prenatal_visits (maternal_record_id, visit_date, weight_kg, bp_systolic, bp_diastolic,
                                          pulse_rate, temperature_c, tt_dose, iron, notes, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $maternalId,
            $this->nullableDate($this->val($data, ['visit_date', 'last_visit_date', 'lastVisitDate'])),
            $this->nullableNumber($this->val($data, ['weight_kg', 'weight'])),
            $sys,
            $dia,
            $this->nullableNumber($this->val($data, ['pulse_rate', 'pr'])),
            $this->nullableNumber($this->val($data, ['temperature_c', 'temp'])),
            $this->ttDose($this->val($data, ['tt_dose', 'ttDose'])),
            $this->bool($this->val($data, ['iron'], false)),
            $this->val($data, ['notes']),
            $userId,
        ]);
        $visitId = (int) $this->pdo->lastInsertId();

        if ($patientId !== null && $sys !== null && $dia !== null) {
            $bpStmt = $this->pdo->prepare(
                'INSERT INTO bp_records (patient_id, maternal_record_id, reading_date, systolic, diastolic, pulse, measured_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $bpStmt->execute([
                $patientId,
                $maternalId,
                $this->nullableDate($this->val($data, ['visit_date', 'last_visit_date', 'lastVisitDate'])),
                $sys,
                $dia,
                $this->nullableNumber($this->val($data, ['pulse_rate', 'pr'])),
                $userId,
            ]);
        }
        return $visitId;
    }

    private function ttDose(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        return preg_match('/(\d+)/', (string) $value, $m) ? (int) $m[1] : null;
    }

    public function create(array $user, array $data): array
    {
        $purokId = $this->purokIdFromPayload($data, $user);
        foreach (['birth_date', 'birthDate', 'last_visit_date', 'lastVisitDate', 'next_visit_date', 'nextVisitDate', 'visit_date'] as $field) {
            if (array_key_exists($field, $data)) {
                $this->requireValidDate($data, [$field], $field);
            }
        }
        $this->requireValidRange($data, ['weight_kg', 'weight'], 'weight', 20, 300);
        $this->requireValidRange($data, ['pulse_rate', 'pr'], 'pulse', 30, 220);
        $this->requireValidRange($data, ['temperature_c', 'temp'], 'temperature', 25, 45);
        $this->pdo->beginTransaction();
        try {
            $patientId = $this->createPatient($data, $purokId, 'Mother');
            $code = (string) $this->val($data, ['maternal_code', 'code'], '');
            if ($code === '') {
                $stmt = $this->pdo->prepare('SELECT patient_code FROM patients WHERE id = ?');
                $stmt->execute([$patientId]);
                $code = (string) $stmt->fetchColumn();
            }
            $stmt = $this->pdo->prepare(
                'INSERT INTO maternal_records (patient_id, maternal_code, purok_id, last_visit_date, next_visit_date,
                                               weight_kg, status, created_by, updated_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $patientId,
                $code,
                $purokId,
                $this->nullableDate($this->val($data, ['last_visit_date', 'lastVisitDate'])),
                $this->nullableDate($this->val($data, ['next_visit_date', 'nextVisitDate'])),
                $this->nullableNumber($this->val($data, ['weight_kg', 'weight'])),
                $this->val($data, ['status']),
                (int) $user['id'],
                (int) $user['id'],
            ]);
            $maternalId = (int) $this->pdo->lastInsertId();
            if ($this->hasVisitPayload($data)) {
                $this->insertVisit($maternalId, $data, (int) $user['id'], $patientId);
            }
            $this->pdo->commit();
            Audit::log((int) $user['id'], 'create', 'maternal_records', $maternalId, null, $data);
            return $this->get($user, $maternalId);
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    private function hasVisitPayload(array $data): bool
    {
        foreach (['bp', 'bp_systolic', 'systolic', 'pr', 'pulse_rate', 'temp', 'temperature_c', 'ttDose', 'tt_dose', 'iron', 'visit_date', 'lastVisitDate'] as $key) {
            if (array_key_exists($key, $data)) {
                return true;
            }
        }
        return false;
    }

    public function update(array $user, int $id, array $data): array
    {
        $row = $this->get($user, $id);
        foreach (['birth_date', 'birthDate', 'last_visit_date', 'lastVisitDate', 'next_visit_date', 'nextVisitDate', 'visit_date'] as $field) {
            if (array_key_exists($field, $data)) {
                $this->requireValidDate($data, [$field], $field);
            }
        }
        $this->requireValidRange($data, ['weight_kg', 'weight'], 'weight', 20, 300);
        $this->requireValidRange($data, ['pulse_rate', 'pr'], 'pulse', 30, 220);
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
                'last_visit_date' => ['last_visit_date', 'lastVisitDate', 'nullableDate'],
                'next_visit_date' => ['next_visit_date', 'nextVisitDate', 'nullableDate'],
                'weight_kg' => ['weight_kg', 'weight', 'nullableNumber'],
                'status' => ['status', 'status', 'raw'],
            ];
            foreach ($map as $column => [$keyA, $keyB, $kind]) {
                if (array_key_exists($keyA, $data) || array_key_exists($keyB, $data)) {
                    $v = $this->val($data, [$keyA, $keyB]);
                    $fields[] = "$column = ?";
                    $params[] = $kind === 'nullableDate' ? $this->nullableDate($v) : ($kind === 'nullableNumber' ? $this->nullableNumber($v) : $v);
                }
            }
            if ($purokId !== null) {
                $fields[] = 'purok_id = ?';
                $params[] = $purokId;
            }
            if ($fields !== []) {
                $fields[] = 'updated_by = ?';
                $params[] = (int) $user['id'];
                $params[] = $id;
                $stmt = $this->pdo->prepare('UPDATE maternal_records SET ' . implode(', ', $fields) . ' WHERE id = ?');
                $stmt->execute($params);
            }
            if ($this->hasVisitPayload($data)) {
                $visitId = (int) $this->val($data, ['visit_id'], 0);
                if ($visitId > 0) {
                    $this->updateVisitRecord($visitId, $id, $data, (int) $row['patient_id']);
                } else {
                    // A record-level update with no explicit visit id updates the
                    // latest visit (or creates one when none exists yet).
                    $latestId = $this->latestVisitId($id);
                    if ($latestId !== null) {
                        $this->updateVisitRecord($latestId, $id, $data, (int) $row['patient_id']);
                    } else {
                        $this->insertVisit($id, $data, (int) $user['id'], (int) $row['patient_id']);
                    }
                }
            }
            $this->pdo->commit();
            Audit::log((int) $user['id'], 'update', 'maternal_records', $id, $row, $data);
            return $this->get($user, $id);
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    private function latestVisitId(int $maternalId): ?int
    {
        $stmt = $this->pdo->prepare(
            'SELECT id FROM prenatal_visits WHERE maternal_record_id = ? ORDER BY visit_date DESC, id DESC LIMIT 1'
        );
        $stmt->execute([$maternalId]);
        $id = $stmt->fetchColumn();
        return $id ? (int) $id : null;
    }

    private function updateVisitRecord(int $visitId, int $maternalId, array $data, ?int $patientId = null): void
    {
        $stmt = $this->pdo->prepare('SELECT * FROM prenatal_visits WHERE id = ? AND maternal_record_id = ? LIMIT 1');
        $stmt->execute([$visitId, $maternalId]);
        $existing = $stmt->fetch();
        if (!$existing) {
            Response::notFound('Prenatal visit not found for this maternal record.');
        }
        [$sys, $dia] = $this->bpParts($data);
        $date = $this->nullableDate($this->val($data, ['visit_date', 'last_visit_date', 'lastVisitDate']));
        $pulse = $this->nullableNumber($this->val($data, ['pulse_rate', 'pr']));
        $iron = array_key_exists('iron', $data) ? $this->bool($data['iron']) : null;
        $upd = $this->pdo->prepare(
            'UPDATE prenatal_visits SET visit_date = COALESCE(?, visit_date), weight_kg = COALESCE(?, weight_kg),
                    bp_systolic = COALESCE(?, bp_systolic), bp_diastolic = COALESCE(?, bp_diastolic),
                    pulse_rate = COALESCE(?, pulse_rate), temperature_c = COALESCE(?, temperature_c),
                    tt_dose = COALESCE(?, tt_dose), iron = COALESCE(?, iron), notes = COALESCE(?, notes)
             WHERE id = ?'
        );
        $upd->execute([
            $date,
            $this->nullableNumber($this->val($data, ['weight_kg', 'weight'])),
            $sys,
            $dia,
            $pulse,
            $this->nullableNumber($this->val($data, ['temperature_c', 'temp'])),
            $this->ttDose($this->val($data, ['tt_dose', 'ttDose'])),
            $iron,
            $this->val($data, ['notes']),
            $visitId,
        ]);

        // Keep the flattened BP ledger in sync with the latest prenatal reading.
        if ($patientId !== null && $sys !== null && $dia !== null) {
            $bp = $this->pdo->prepare('SELECT id FROM bp_records WHERE maternal_record_id = ? ORDER BY id DESC LIMIT 1');
            $bp->execute([$maternalId]);
            $bpId = $bp->fetchColumn();
            $readingDate = $date ?? $existing['visit_date'];
            if ($bpId) {
                $this->pdo->prepare(
                    'UPDATE bp_records SET reading_date = COALESCE(?, reading_date), systolic = ?, diastolic = ?,
                            pulse = COALESCE(?, pulse) WHERE id = ?'
                )->execute([$readingDate, $sys, $dia, $pulse, $bpId]);
            } else {
                $this->pdo->prepare(
                    'INSERT INTO bp_records (patient_id, maternal_record_id, reading_date, systolic, diastolic, pulse)
                     VALUES (?, ?, ?, ?, ?, ?)'
                )->execute([$patientId, $maternalId, $readingDate, $sys, $dia, $pulse]);
            }
        }
    }

    public function delete(array $user, int $id): void
    {
        $row = $this->get($user, $id);
        $this->pdo->prepare('UPDATE maternal_records SET deleted_at = NOW(), updated_by = ? WHERE id = ?')
            ->execute([(int) $user['id'], $id]);
        Audit::log((int) $user['id'], 'delete', 'maternal_records', $id, $row, null);
    }

    public function listVisits(array $user, int $maternalId): array
    {
        $this->get($user, $maternalId);
        $stmt = $this->pdo->prepare(
            'SELECT * FROM prenatal_visits WHERE maternal_record_id = ? ORDER BY visit_date DESC, id DESC'
        );
        $stmt->execute([$maternalId]);
        return $stmt->fetchAll();
    }

    public function addVisit(array $user, int $maternalId, array $data): array
    {
        $row = $this->get($user, $maternalId);
        foreach (['visit_date', 'lastVisitDate', 'last_visit_date'] as $field) {
            if (array_key_exists($field, $data)) {
                $this->requireValidDate($data, [$field], $field);
            }
        }
        [$sys, $dia] = $this->bpParts($data);
        if (($sys !== null || $dia !== null) && ($sys === null || $dia === null)) {
            Response::validation(['blood_pressure' => 'Systolic and diastolic readings must both be provided.']);
        }
        if ($sys !== null && ($sys < 40 || $sys > 300 || $dia < 20 || $dia > 200)) {
            Response::validation(['blood_pressure' => 'Systolic and diastolic values are out of range.']);
        }
        $visitId = $this->insertVisit($maternalId, $data, (int) $user['id'], (int) $row['patient_id']);
        Audit::log((int) $user['id'], 'create', 'prenatal_visits', $visitId, null, $data);
        return $this->get($user, $maternalId);
    }
}

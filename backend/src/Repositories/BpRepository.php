<?php
declare(strict_types=1);

namespace EBH\Repositories;

use Rbac;
use Response;
use Audit;

final class BpRepository extends BaseRepository
{
    private function decorate(array $rows): array
    {
        foreach ($rows as &$row) {
            $sys = $row['systolic'] !== null ? (int) $row['systolic'] : null;
            $dia = $row['diastolic'] !== null ? (int) $row['diastolic'] : null;
            $row['monitoring_indicator'] = ($sys === null || $dia === null)
                ? 'insufficient reading'
                : (($sys >= 140 || $dia >= 90) ? 'requires monitoring' : 'no elevated range recorded');
        }
        return $rows;
    }

    private function baseSelect(): string
    {
        return 'SELECT b.*, p.full_name, p.patient_code, p.purok_id, pk.purok_key, pk.name AS purok_name
                FROM bp_records b
                JOIN patients p ON p.id = b.patient_id
                LEFT JOIN puroks pk ON pk.id = p.purok_id';
    }

    public function list(array $user, array $q): array
    {
        [$page, $perPage, $offset] = $this->pagination($q);
        [$scope, $params] = Rbac::scopeClause($user, 'p.purok_id');
        $where = [$scope];
        if (!empty($q['purok_id'])) {
            $where[] = 'p.purok_id = ?';
            $params[] = (int) $q['purok_id'];
        }
        if (!empty($q['patient_id'])) {
            $where[] = 'b.patient_id = ?';
            $params[] = (int) $q['patient_id'];
        }
        if (!empty($q['q'])) {
            $where[] = '(p.full_name LIKE ? OR p.patient_code LIKE ?)';
            $like = '%' . $q['q'] . '%';
            $params[] = $like;
            $params[] = $like;
        }
        $sqlWhere = implode(' AND ', $where);
        $count = $this->pdo->prepare("SELECT COUNT(*) FROM bp_records b JOIN patients p ON p.id = b.patient_id WHERE $sqlWhere");
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        $sql = $this->baseSelect() . " WHERE $sqlWhere ORDER BY b.reading_date DESC, b.id DESC LIMIT $perPage OFFSET $offset";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return [$this->decorate($stmt->fetchAll()), $this->meta($total, $page, $perPage)];
    }

    public function get(array $user, int $id): array
    {
        $stmt = $this->pdo->prepare($this->baseSelect() . ' WHERE b.id = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            $this->deleted();
        }
        $this->assertScoped($user, (int) $row['purok_id']);
        return $this->decorate([$row])[0];
    }

    public function create(array $user, array $data): array
    {
        $patientId = (int) $this->val($data, ['patient_id'], 0);
        if ($patientId <= 0) {
            Response::validation(['patient_id' => 'Patient is required.']);
        }
        $patient = $this->findPatient($patientId);
        if (!$patient) {
            Response::validation(['patient_id' => 'Patient does not exist.']);
        }
        $this->assertScoped($user, (int) $patient['purok_id']);
        [$sys, $dia] = $this->bpParts($data);
        if ($sys === null || $dia === null) {
            Response::validation(['systolic' => 'Systolic and diastolic readings are required.']);
        }
        if ($sys < 40 || $sys > 300 || $dia < 20 || $dia > 200) {
            Response::validation(['blood_pressure' => 'Systolic and diastolic values are out of range.']);
        }
        $readingDate = $this->nullableDate($this->val($data, ['reading_date', 'date', 'visit_date']));
        if (($this->val($data, ['reading_date', 'date', 'visit_date']) !== null)
            && $this->val($data, ['reading_date', 'date', 'visit_date']) !== ''
            && $readingDate === null) {
            Response::validation(['reading_date' => 'Reading date must be valid (YYYY-MM-DD).']);
        }
        $pulse = $this->nullableNumber($this->val($data, ['pulse', 'pr', 'pulse_rate']));
        if ($pulse !== null && (!is_numeric($pulse) || (int) $pulse < 30 || (int) $pulse > 220)) {
            Response::validation(['pulse' => 'Pulse is out of range.']);
        }
        $stmt = $this->pdo->prepare(
            'INSERT INTO bp_records (patient_id, maternal_record_id, reading_date, systolic, diastolic, pulse, notes, measured_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $patientId,
            $this->val($data, ['maternal_record_id']),
            $this->nullableDate($this->val($data, ['reading_date', 'date', 'visit_date'])),
            $sys,
            $dia,
            $this->nullableNumber($this->val($data, ['pulse', 'pr', 'pulse_rate'])),
            $this->val($data, ['notes']),
            (int) $user['id'],
        ]);
        $id = (int) $this->pdo->lastInsertId();
        Audit::log((int) $user['id'], 'create', 'bp_records', $id, null, $data);
        return $this->get($user, $id);
    }

    public function update(array $user, int $id, array $data): array
    {
        $row = $this->get($user, $id);
        [$sys, $dia] = $this->bpParts($data);
        if (array_key_exists('systolic', $data) || array_key_exists('bp_systolic', $data)
            || array_key_exists('diastolic', $data) || array_key_exists('bp_diastolic', $data)
            || array_key_exists('bp', $data) || array_key_exists('blood_pressure', $data)) {
            if ($sys === null || $dia === null || $sys < 40 || $sys > 300 || $dia < 20 || $dia > 200) {
                Response::validation(['blood_pressure' => 'Systolic and diastolic values are out of range.']);
            }
        }
        foreach (['reading_date', 'date', 'visit_date'] as $field) {
            if (array_key_exists($field, $data) && $data[$field] !== null && $data[$field] !== ''
                && $this->nullableDate($data[$field]) === null) {
                Response::validation([$field => 'Must be a valid date (YYYY-MM-DD).']);
            }
        }
        $stmt = $this->pdo->prepare(
            'UPDATE bp_records SET reading_date = COALESCE(?, reading_date), systolic = COALESCE(?, systolic),
                    diastolic = COALESCE(?, diastolic), pulse = COALESCE(?, pulse), notes = COALESCE(?, notes)
             WHERE id = ?'
        );
        $stmt->execute([
            $this->nullableDate($this->val($data, ['reading_date', 'date', 'visit_date'])),
            $sys,
            $dia,
            $this->nullableNumber($this->val($data, ['pulse', 'pr', 'pulse_rate'])),
            $this->val($data, ['notes']),
            $id,
        ]);
        Audit::log((int) $user['id'], 'update', 'bp_records', $id, $row, $data);
        return $this->get($user, $id);
    }

    public function delete(array $user, int $id): void
    {
        $row = $this->get($user, $id);
        $this->pdo->prepare('DELETE FROM bp_records WHERE id = ?')->execute([$id]);
        Audit::log((int) $user['id'], 'delete', 'bp_records', $id, $row, null);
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
        return [
            ($sys === null || $sys === '') ? null : (int) $sys,
            ($dia === null || $dia === '') ? null : (int) $dia,
        ];
    }
}

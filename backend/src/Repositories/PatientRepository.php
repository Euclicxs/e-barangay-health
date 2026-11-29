<?php
declare(strict_types=1);

namespace EBH\Repositories;

use Rbac;
use Response;
use Audit;

final class PatientRepository extends BaseRepository
{
    public function list(array $user, array $q): array
    {
        [$page, $perPage, $offset] = $this->pagination($q);
        [$scope, $scopeParams] = Rbac::scopeClause($user, 'p.purok_id');
        $where = ['p.deleted_at IS NULL', $scope];
        $params = $scopeParams;

        if (!empty($q['purok_id'])) {
            $where[] = 'p.purok_id = ?';
            $params[] = (int) $q['purok_id'];
        }
        if (!empty($q['q'])) {
            $where[] = '(p.full_name LIKE ? OR p.patient_code LIKE ?)';
            $like = '%' . $q['q'] . '%';
            $params[] = $like;
            $params[] = $like;
        }
        if (!empty($q['type'])) {
            $where[] = 'p.patient_type = ?';
            $params[] = $q['type'];
        }
        $sqlWhere = implode(' AND ', $where);

        $count = $this->pdo->prepare("SELECT COUNT(*) FROM patients p WHERE $sqlWhere");
        $count->execute($params);
        $total = (int) $count->fetchColumn();

        $sql = "SELECT p.*, pk.purok_key, pk.name AS purok_name
                FROM patients p LEFT JOIN puroks pk ON pk.id = p.purok_id
                WHERE $sqlWhere ORDER BY p.full_name ASC LIMIT $perPage OFFSET $offset";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return [$stmt->fetchAll(), $this->meta($total, $page, $perPage)];
    }

    public function get(array $user, int $id): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT p.*, pk.purok_key, pk.name AS purok_name
             FROM patients p LEFT JOIN puroks pk ON pk.id = p.purok_id
             WHERE p.id = ? AND p.deleted_at IS NULL LIMIT 1'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            $this->deleted();
        }
        $this->assertScoped($user, (int) $row['purok_id']);
        return $row;
    }

    public function create(array $user, array $data): array
    {
        $purokId = $this->purokIdFromPayload($data, $user);
        $id = $this->createPatient($data, $purokId, (string) $this->val($data, ['patient_type', 'type'], 'General'));
        Audit::log((int) $user['id'], 'create', 'patients', $id, null, $data);
        return $this->get($user, $id);
    }

    public function update(array $user, int $id, array $data): array
    {
        $row = $this->get($user, $id);
        $this->requireValidDate($data, ['birth_date', 'birthDate'], 'birth_date');
        if (array_key_exists('sex', $data) && !in_array((string) $data['sex'], ['Male', 'Female', 'Unknown'], true)) {
            Response::validation(['sex' => 'Sex must be Male, Female, or Unknown.']);
        }
        $purokId = null;
        if (array_key_exists('purok_id', $data) || array_key_exists('purok_key', $data) || array_key_exists('purokKey', $data)) {
            $purokId = $this->purokIdFromPayload($data, $user);
        }
        $this->updatePatient($id, $data, $purokId);
        Audit::log((int) $user['id'], 'update', 'patients', $id, $row, $data);
        return $this->get($user, $id);
    }

    public function delete(array $user, int $id): void
    {
        $row = $this->get($user, $id);
        $tables = [
            'children' => 'patient_id',
            'maternal_records' => 'patient_id',
            'bp_records' => 'patient_id',
            'animal_bite_cases' => 'patient_id',
            'referrals' => 'patient_id',
        ];
        foreach ($tables as $table => $column) {
            $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM `$table` WHERE `$column` = ?");
            $stmt->execute([$id]);
            if ((int) $stmt->fetchColumn() > 0) {
                Response::error('CONFLICT', 'This patient has linked health records and cannot be deleted.', 409);
            }
        }
        $stmt = $this->pdo->prepare('UPDATE patients SET deleted_at = NOW() WHERE id = ?');
        $stmt->execute([$id]);
        Audit::log((int) $user['id'], 'delete', 'patients', $id, $row, null);
    }
}

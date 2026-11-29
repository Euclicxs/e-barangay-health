<?php
declare(strict_types=1);

namespace EBH\Repositories;

use Rbac;
use Response;
use Audit;

final class PurokRepository extends BaseRepository
{
    private function attachBhws(array $rows): array
    {
        if ($rows === []) {
            return $rows;
        }
        $ids = array_map(static fn ($r) => (int) $r['id'], $rows);
        $in = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT bp.purok_id, u.id, u.first_name, u.middle_initial, u.last_name
             FROM bhw_puroks bp JOIN users u ON u.id = bp.bhw_id
             WHERE bp.purok_id IN ($in) AND u.deleted_at IS NULL AND u.status = 'active'
             ORDER BY u.last_name"
        );
        $stmt->execute($ids);
        $grouped = [];
        foreach ($stmt->fetchAll() as $u) {
            $grouped[(int) $u['purok_id']][] = $u;
        }
        foreach ($rows as &$row) {
            $users = $grouped[(int) $row['id']] ?? [];
            $row['bhw_count'] = count($users);
            $row['bhw_names'] = implode(' & ', array_map(
                static fn ($u) => trim($u['first_name'] . ' ' . ($u['middle_initial'] ? $u['middle_initial'] . '. ' : '') . $u['last_name']),
                $users
            ));
        }
        return $rows;
    }

    public function list(array $user, array $q): array
    {
        [$scope, $params] = Rbac::scopeClause($user, 'id');
        $where = [$scope];
        if (!empty($q['q'])) {
            $where[] = '(name LIKE ? OR purok_key LIKE ?)';
            $like = '%' . $q['q'] . '%';
            array_push($params, $like, $like);
        }
        $stmt = $this->pdo->prepare('SELECT * FROM puroks WHERE ' . implode(' AND ', $where) . ' ORDER BY name ASC');
        $stmt->execute($params);
        $rows = $this->attachBhws($stmt->fetchAll());
        return [$rows, ['total' => count($rows)]];
    }

    public function all(): array
    {
        return $this->attachBhws($this->pdo->query('SELECT * FROM puroks ORDER BY name ASC')->fetchAll());
    }

    public function get(array $user, int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM puroks WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            $this->deleted();
        }
        $this->assertScoped($user, $id);
        return $this->attachBhws([$row])[0];
    }

    public function create(array $user, array $data): array
    {
        Rbac::requireAdmin($user);
        $name = trim((string) $this->val($data, ['name'], ''));
        $key = trim((string) $this->val($data, ['purok_key', 'purokKey'], ''));
        if ($name === '') {
            Response::validation(['name' => 'Purok name is required.']);
        }
        $status = (string) $this->val($data, ['status'], 'active');
        if (!in_array($status, ['active', 'inactive'], true)) {
            Response::validation(['status' => 'Status must be active or inactive.']);
        }
        if ($key === '') {
            $key = strtolower(preg_replace('/[^a-z0-9]/i', '', $name));
        }
        $check = $this->pdo->prepare('SELECT COUNT(*) FROM puroks WHERE purok_key = ?');
        $check->execute([$key]);
        if ((int) $check->fetchColumn() > 0) {
            Response::duplicate('A purok with this key already exists.');
        }
        $stmt = $this->pdo->prepare('INSERT INTO puroks (purok_key, name, households, status) VALUES (?, ?, ?, ?)');
        $households = (int) $this->val($data, ['households'], 0);
        if ($households < 0) {
            Response::validation(['households' => 'Households must be zero or greater.']);
        }
        $stmt->execute([$key, $name, $households, $status]);
        $id = (int) $this->pdo->lastInsertId();
        Audit::log((int) $user['id'], 'create', 'puroks', $id, null, $data);
        return $this->get($user, $id);
    }

    public function update(array $user, int $id, array $data): array
    {
        Rbac::requireAdmin($user);
        $row = $this->get($user, $id);
        if (array_key_exists('status', $data) && !in_array((string) $data['status'], ['active', 'inactive'], true)) {
            Response::validation(['status' => 'Status must be active or inactive.']);
        }
        if (array_key_exists('households', $data) && (!is_numeric($data['households']) || (int) $data['households'] < 0)) {
            Response::validation(['households' => 'Households must be zero or greater.']);
        }
        $fields = [];
        $params = [];
        foreach (['name' => ['name'], 'households' => ['households'], 'status' => ['status'], 'purok_key' => ['purok_key', 'purokKey']] as $column => $keys) {
            if (array_key_exists($keys[0], $data) || (isset($keys[1]) && array_key_exists($keys[1], $data))) {
                $fields[] = "$column = ?";
                $params[] = $this->val($data, $keys);
            }
        }
        if ($fields !== []) {
            $params[] = $id;
            $stmt = $this->pdo->prepare('UPDATE puroks SET ' . implode(', ', $fields) . ' WHERE id = ?');
            $stmt->execute($params);
        }
        Audit::log((int) $user['id'], 'update', 'puroks', $id, $row, $data);
        return $this->get($user, $id);
    }

    public function delete(array $user, int $id): void
    {
        Rbac::requireAdmin($user);
        $row = $this->get($user, $id);
        $refs = $this->pdo->prepare('SELECT COUNT(*) FROM patients WHERE purok_id = ?');
        $refs->execute([$id]);
        if ((int) $refs->fetchColumn() > 0) {
            Response::error('DUPLICATE', 'This purok has linked patients and cannot be deleted. Set it inactive instead.', 409);
        }
        $this->pdo->prepare('DELETE FROM puroks WHERE id = ?')->execute([$id]);
        Audit::log((int) $user['id'], 'delete', 'puroks', $id, $row, null);
    }
}

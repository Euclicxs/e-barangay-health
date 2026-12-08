<?php
declare(strict_types=1);

namespace EBH\Repositories;

use Rbac;
use Response;
use Audit;

final class UserRepository extends BaseRepository
{
    private function attachPuroks(array $rows): array
    {
        if ($rows === []) {
            return $rows;
        }
        $ids = array_map(static fn ($r) => (int) $r['id'], $rows);
        $in = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT bp.bhw_id, p.id, p.purok_key, p.name
             FROM bhw_puroks bp JOIN puroks p ON p.id = bp.purok_id
             WHERE bp.bhw_id IN ($in) ORDER BY p.name"
        );
        $stmt->execute($ids);
        $grouped = [];
        foreach ($stmt->fetchAll() as $purok) {
            $grouped[(int) $purok['bhw_id']][] = [
                'id' => (int) $purok['id'],
                'purok_key' => $purok['purok_key'],
                'name' => $purok['name'],
            ];
        }
        foreach ($rows as &$row) {
            $row['assigned_puroks'] = $grouped[(int) $row['id']] ?? [];
            $row['full_name'] = trim(
                $row['first_name'] . ' ' . ($row['middle_initial'] ? $row['middle_initial'] . '. ' : '') . $row['last_name']
            );
        }
        return $rows;
    }

    public function list(array $user, array $q): array
    {
        [$page, $perPage, $offset] = $this->pagination($q);
        $where = ['deleted_at IS NULL'];
        $params = [];
        if (!empty($q['role'])) {
            $where[] = 'role = ?';
            $params[] = $q['role'];
        }
        if (!empty($q['status'])) {
            $where[] = 'status = ?';
            $params[] = $q['status'];
        }
        if (!empty($q['q'])) {
            $where[] = '(username LIKE ? OR first_name LIKE ? OR last_name LIKE ?)';
            $like = '%' . $q['q'] . '%';
            array_push($params, $like, $like, $like);
        }
        $sqlWhere = implode(' AND ', $where);
        $count = $this->pdo->prepare("SELECT COUNT(*) FROM users WHERE $sqlWhere");
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        $sql = "SELECT id, username, role, first_name, middle_initial, last_name, contact, dob, receiving_facility, status,
                       must_change_password, last_login_at, created_at, updated_at
                FROM users WHERE $sqlWhere ORDER BY role ASC, last_name ASC LIMIT $perPage OFFSET $offset";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return [$this->attachPuroks($stmt->fetchAll()), $this->meta($total, $page, $perPage)];
    }

    public function get(array $user, int $id): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, username, role, first_name, middle_initial, last_name, contact, dob, receiving_facility, status,
                    must_change_password, last_login_at, created_at, updated_at
             FROM users WHERE id = ? AND deleted_at IS NULL LIMIT 1'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            $this->deleted();
        }
        return $this->attachPuroks([$row])[0];
    }

    private function syncPuroks(int $userId, array $purokIds, int $actorUserId): void
    {
        $oldStmt = $this->pdo->prepare(
            'SELECT purok_id FROM bhw_puroks WHERE bhw_id = ? ORDER BY purok_id'
        );
        $oldStmt->execute([$userId]);
        $oldIds = array_map('intval', $oldStmt->fetchAll(\PDO::FETCH_COLUMN));

        $this->pdo->prepare('DELETE FROM bhw_puroks WHERE bhw_id = ?')->execute([$userId]);
        $stmt = $this->pdo->prepare('INSERT INTO bhw_puroks (bhw_id, purok_id) VALUES (?, ?)');
        $newIds = [];
        foreach (array_unique(array_map('intval', $purokIds)) as $purokId) {
            if ($purokId > 0) {
                $check = $this->pdo->prepare('SELECT COUNT(*) FROM puroks WHERE id = ?');
                $check->execute([$purokId]);
                if ((int) $check->fetchColumn() === 0) {
                    Response::validation(['assignedPuroks' => 'One or more selected Puroks do not exist.']);
                }
                $stmt->execute([$userId, $purokId]);
                $newIds[] = $purokId;
            }
        }
        sort($oldIds);
        sort($newIds);
        if ($oldIds !== $newIds) {
            Audit::log($actorUserId, 'purok_assignment_change', 'users', $userId, ['purok_ids' => $oldIds], ['purok_ids' => $newIds]);
        }
    }

    public function create(array $user, array $data): array
    {
        $username = trim((string) $this->val($data, ['username'], ''));
        if ($username === '') {
            $username = strtolower(preg_replace('/[^a-z0-9]/i', '', (string) $this->val($data, ['firstName', 'first_name'], '')) . (string) $this->val($data, ['lastName', 'last_name'], ''));
        }
        $check = $this->pdo->prepare('SELECT COUNT(*) FROM users WHERE username = ?');
        $check->execute([$username]);
        if ((int) $check->fetchColumn() > 0) {
            Response::duplicate('Username already exists.');
        }
        $plain = (string) $this->val($data, ['password'], '');
        if ($plain === '') {
            $plain = strtolower(preg_replace('/[^a-z0-9]/i', '', (string) $this->val($data, ['firstName', 'first_name'], '') . (string) $this->val($data, ['lastName', 'last_name'], ''))) . '123';
        }
        if (mb_strlen($plain) < 8) {
            Response::validation(['password' => 'Password must be at least 8 characters.']);
        }
        $firstName = trim((string) $this->val($data, ['firstName', 'first_name'], ''));
        $lastName = trim((string) $this->val($data, ['lastName', 'last_name'], ''));
        if ($firstName === '' || $lastName === '') {
            Response::validation([
                'firstName' => $firstName === '' ? 'First name is required.' : null,
                'lastName' => $lastName === '' ? 'Last name is required.' : null,
            ]);
        }
        $role = (string) $this->val($data, ['role'], 'bhw');
        $status = (string) $this->val($data, ['status'], 'active');
        if (!in_array($role, ['admin', 'bhw', 'receiving'], true)) {
            Response::validation(['role' => 'Role must be admin, bhw, or receiving.']);
        }
        if (!in_array($status, ['active', 'inactive'], true)) {
            Response::validation(['status' => 'Status must be active or inactive.']);
        }
        $receivingFacility = trim((string) $this->val($data, ['receivingFacility', 'receiving_facility'], ''));
        if ($role === 'receiving' && $receivingFacility === '') {
            Response::validation(['receiving_facility' => 'Receiving-facility name is required for receiving users.']);
        }
        $stmt = $this->pdo->prepare(
            'INSERT INTO users (username, password_hash, role, first_name, middle_initial, last_name, contact, dob, receiving_facility,
                                status, must_change_password)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $username,
            password_hash($plain, PASSWORD_ARGON2ID),
            $role,
            $firstName,
            $this->val($data, ['middleInitial', 'middle_initial']),
            (string) $this->val($data, ['lastName', 'last_name'], ''),
            $this->val($data, ['contact']),
            $this->nullableDate($this->val($data, ['dob'])),
            $role === 'receiving' ? $receivingFacility : null,
            $status,
            0,
        ]);
        $id = (int) $this->pdo->lastInsertId();
        $puroks = $data['assignedPuroks'] ?? $data['assigned_puroks'] ?? [];
        if (is_array($puroks)) {
            $this->syncPuroks($id, $puroks, (int) $user['id']);
        }
        Audit::log((int) $user['id'], 'create', 'users', $id, null, ['username' => $username, 'role' => $data['role'] ?? 'bhw']);
        return $this->get($user, $id);
    }

    public function update(array $user, int $id, array $data): array
    {
        $row = $this->get($user, $id);
        $firstName = trim((string) $this->val($data, ['firstName', 'first_name'], $row['first_name']));
        $lastName = trim((string) $this->val($data, ['lastName', 'last_name'], $row['last_name']));
        if ($firstName === '' || $lastName === '') {
            Response::validation([
                'firstName' => $firstName === '' ? 'First name is required.' : null,
                'lastName' => $lastName === '' ? 'Last name is required.' : null,
            ]);
        }
        if (array_key_exists('role', $data) && !in_array((string) $data['role'], ['admin', 'bhw', 'receiving'], true)) {
            Response::validation(['role' => 'Role must be admin, bhw, or receiving.']);
        }
        if (array_key_exists('status', $data) && !in_array((string) $data['status'], ['active', 'inactive'], true)) {
            Response::validation(['status' => 'Status must be active or inactive.']);
        }
        $fields = [];
        $params = [];
        $map = [
            'first_name' => ['firstName', 'first_name'],
            'middle_initial' => ['middleInitial', 'middle_initial'],
            'last_name' => ['lastName', 'last_name'],
            'contact' => ['contact'],
            'status' => ['status'],
            'role' => ['role'],
            'receiving_facility' => ['receivingFacility', 'receiving_facility'],
        ];
        foreach ($map as $column => $keys) {
            if (array_key_exists($keys[0], $data) || (isset($keys[1]) && array_key_exists($keys[1], $data))) {
                $fields[] = "$column = ?";
                $params[] = $this->val($data, $keys);
            }
        }
        if (array_key_exists('dob', $data)) {
            $fields[] = 'dob = ?';
            $params[] = $this->nullableDate($data['dob']);
        }
        if (!empty($fields)) {
            $params[] = $id;
            $stmt = $this->pdo->prepare('UPDATE users SET ' . implode(', ', $fields) . ' WHERE id = ?');
            $stmt->execute($params);
        }
        $puroks = $data['assignedPuroks'] ?? $data['assigned_puroks'] ?? null;
        if (is_array($puroks)) {
            $this->syncPuroks($id, $puroks, (int) $user['id']);
        }
        Audit::log((int) $user['id'], 'update', 'users', $id, $row, ['status' => $data['status'] ?? null]);
        return $this->get($user, $id);
    }

    public function delete(array $user, int $id): void
    {
        if ((int) $user['id'] === $id) {
            Response::validation(['id' => 'You cannot delete your own account.']);
        }
        $row = $this->get($user, $id);
        $this->pdo->prepare('UPDATE users SET deleted_at = NOW(), status = ? WHERE id = ?')->execute(['inactive', $id]);
        $this->pdo->prepare('UPDATE user_sessions SET revoked_at = NOW() WHERE user_id = ? AND revoked_at IS NULL')->execute([$id]);
        Audit::log((int) $user['id'], 'delete', 'users', $id, $row, null);
    }

    public function setStatus(array $user, int $id, string $status): array
    {
        if (!in_array($status, ['active', 'inactive'], true)) {
            Response::validation(['status' => 'Status must be active or inactive.']);
        }
        $row = $this->get($user, $id);
        $this->pdo->prepare('UPDATE users SET status = ? WHERE id = ?')->execute([$status, $id]);
        if ($status === 'inactive') {
            $this->pdo->prepare('UPDATE user_sessions SET revoked_at = NOW() WHERE user_id = ? AND revoked_at IS NULL')->execute([$id]);
        }
        Audit::log((int) $user['id'], 'status', 'users', $id, $row, ['status' => $status]);
        return $this->get($user, $id);
    }

    public function resetPassword(array $user, int $id, ?string $password = null): array
    {
        $row = $this->get($user, $id);
        $plain = $password ?: (strtolower(preg_replace('/[^a-z0-9]/i', '', $row['first_name'] . $row['last_name'])) . '123');
        if (mb_strlen($plain) < 8) {
            Response::validation(['password' => 'Password must be at least 8 characters.']);
        }
        $this->pdo->prepare('UPDATE users SET password_hash = ?, must_change_password = 0, password_changed_at = NOW() WHERE id = ?')
            ->execute([password_hash($plain, PASSWORD_ARGON2ID), $id]);
        $this->pdo->prepare('UPDATE user_sessions SET revoked_at = NOW() WHERE user_id = ? AND revoked_at IS NULL')->execute([$id]);
        Audit::log((int) $user['id'], 'reset_password', 'users', $id, null, null);
        return $this->get($user, $id);
    }
}

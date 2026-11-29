<?php
declare(strict_types=1);

namespace EBH\Repositories;

use Rbac;
use Response;
use Audit;

final class ReferralRepository extends BaseRepository
{
    private function baseSelect(): string
    {
        return 'SELECT r.*, p.patient_code, p.full_name, p.sex, p.address, p.contact,
                       pk.purok_key, pk.name AS purok_name,
                       u.first_name AS ref_first, u.middle_initial AS ref_mi, u.last_name AS ref_last
                FROM referrals r
                JOIN patients p ON p.id = r.patient_id
                JOIN puroks pk ON pk.id = r.purok_id
                LEFT JOIN users u ON u.id = r.referred_by_user_id';
    }

    private function decorate(array $rows): array
    {
        foreach ($rows as &$row) {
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
        $where = ['r.deleted_at IS NULL'];
        $params = [];
        if (($user['role'] ?? '') === 'receiving') {
            $facility = $this->receivingFacility($user);
            if ($facility === null || $facility === '') {
                $where[] = '1 = 0';
            } else {
                $where[] = 'r.facility = ?';
                $params[] = $facility;
            }
        } else {
            [$scope, $scopeParams] = Rbac::scopeClause($user, 'r.purok_id');
            $where[] = $scope;
            $params = $scopeParams;
        }
        if (!empty($q['purok_id'])) {
            $where[] = 'r.purok_id = ?';
            $params[] = (int) $q['purok_id'];
        }
        if (!empty($q['status'])) {
            $where[] = 'r.referral_status = ?';
            $params[] = $q['status'];
        }
        if (!empty($q['q'])) {
            $where[] = '(p.full_name LIKE ? OR r.referral_code LIKE ?)';
            $like = '%' . $q['q'] . '%';
            $params[] = $like;
            $params[] = $like;
        }
        $sqlWhere = implode(' AND ', $where);
        $count = $this->pdo->prepare("SELECT COUNT(*) FROM referrals r JOIN patients p ON p.id = r.patient_id WHERE $sqlWhere");
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        $sql = $this->baseSelect() . " WHERE $sqlWhere ORDER BY r.refer_date DESC, r.id DESC LIMIT $perPage OFFSET $offset";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return [$this->decorate($stmt->fetchAll()), $this->meta($total, $page, $perPage)];
    }

    public function get(array $user, int $id): array
    {
        $stmt = $this->pdo->prepare($this->baseSelect() . ' WHERE r.id = ? AND r.deleted_at IS NULL LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            $this->deleted();
        }
        $this->assertReferralAccess($user, $row);
        return $this->decorate([$row])[0];
    }

    private function receivingFacility(array $user): ?string
    {
        $stmt = $this->pdo->prepare('SELECT receiving_facility FROM users WHERE id = ? AND deleted_at IS NULL LIMIT 1');
        $stmt->execute([(int) $user['id']]);
        $facility = $stmt->fetchColumn();
        return $facility ? (string) $facility : null;
    }

    private function assertReferralAccess(array $user, array $row): void
    {
        if (($user['role'] ?? '') === 'receiving') {
            $facility = $this->receivingFacility($user);
            if ($facility === null || $facility !== (string) ($row['facility'] ?? '')) {
                Response::forbidden('You do not have access to this referral.');
            }
            return;
        }
        $this->assertScoped($user, (int) $row['purok_id']);
    }

    private function normalizeStatus(string $status): string
    {
        return match ($status) {
            'Accepted', 'Received' => 'Received',
            'Created', 'Pending', 'Received', 'Under Follow-up',
            'Completed', 'Rejected', 'Cancelled' => $status,
            default => '',
        };
    }

    private function transition(array $user, int $id, string $targetStatus, array $data = []): array
    {
        $row = $this->get($user, $id);
        $old = (string) $row['referral_status'];
        $target = $this->normalizeStatus($targetStatus);
        $role = (string) ($user['role'] ?? '');
        if (in_array($target, ['Completed', 'Rejected', 'Cancelled'], true) && $role === 'receiving') {
            Response::forbidden('Receiving-facility users cannot close this referral.');
        }
        $allowed = match ($old) {
            'Created', 'Pending' => ['Received', 'Rejected', 'Cancelled'],
            'Received' => ['Under Follow-up', 'Completed', 'Rejected', 'Cancelled'],
            'Under Follow-up' => ['Completed', 'Rejected', 'Cancelled'],
            'Completed', 'Rejected', 'Cancelled' => [],
            default => [],
        };
        if (!in_array($target, $allowed, true)) {
            Response::error('CONFLICT', "Referral cannot transition from $old to $target.", 409);
        }

        if ($target === 'Received' && $role !== 'receiving' && $role !== 'admin') {
            Response::forbidden('Only a receiving-facility user or administrator can verify or receive this referral.');
        }

        $fields = ['referral_status = ?'];
        $params = [$target];
        if ($target === 'Received') {
            $fields[] = 'received_at = COALESCE(received_at, NOW())';
            $fields[] = 'received_date = COALESCE(received_date, CURDATE())';
            $fields[] = 'received_by_user_id = ?';
            $params[] = (int) $user['id'];
        } elseif ($target === 'Under Follow-up') {
            $fields[] = 'under_follow_up_at = COALESCE(under_follow_up_at, NOW())';
        } elseif ($target === 'Completed') {
            $fields[] = 'completed_date = COALESCE(completed_date, CURDATE())';
        } elseif ($target === 'Cancelled') {
            $fields[] = 'cancelled_at = NOW()';
            $fields[] = 'cancelled_by_user_id = ?';
            $params[] = (int) $user['id'];
        }
        if (array_key_exists('notes', $data)) {
            $fields[] = 'notes = ?';
            $params[] = $data['notes'];
        }
        $fields[] = 'updated_by = ?';
        $params[] = (int) $user['id'];
        $params[] = $id;
        $stmt = $this->pdo->prepare('UPDATE referrals SET ' . implode(', ', $fields) . ' WHERE id = ?');
        $stmt->execute($params);
        Audit::log((int) $user['id'], 'referral_status_change', 'referrals', $id,
            ['referral_status' => $old],
            ['referral_status' => $target, 'receiving_user_id' => $target === 'Received' ? (int) $user['id'] : null]);
        return $this->get($user, $id);
    }

    public function verify(array $user, string $token): array
    {
        Rbac::requireReceiving($user);
        $stmt = $this->pdo->prepare($this->baseSelect() . ' WHERE r.qr_token = ? AND r.deleted_at IS NULL LIMIT 1');
        $stmt->execute([$token]);
        $row = $stmt->fetch();
        if (!$row) {
            Response::notFound('Referral token not found.');
        }
        $this->assertReferralAccess($user, $row);
        Audit::log((int) $user['id'], 'referral_verification', 'referrals', (int) $row['id'], null,
            ['qr_token_verified' => true, 'referral_status' => $row['referral_status']]);
        return $this->decorate([$row])[0];
    }

    public function receive(array $user, int $id, array $data = []): array
    {
        Rbac::requireReceiving($user);
        return $this->transition($user, $id, 'Received', $data);
    }

    public function followUp(array $user, int $id, array $data = []): array
    {
        return $this->transition($user, $id, 'Under Follow-up', $data);
    }

    public function complete(array $user, int $id, array $data = []): array
    {
        return $this->transition($user, $id, 'Completed', $data);
    }

    public function reject(array $user, int $id, array $data = []): array
    {
        return $this->transition($user, $id, 'Rejected', $data);
    }

    public function cancel(array $user, int $id, array $data = []): array
    {
        return $this->transition($user, $id, 'Cancelled', $data);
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

    public function create(array $user, array $data): array
    {
        $purokId = $this->purokIdFromPayload($data, $user);
        foreach (['refer_date', 'referDate', 'received_date', 'receivedDate', 'completed_date', 'completedDate'] as $field) {
            if (array_key_exists($field, $data)) {
                $this->requireValidDate($data, [$field], $field);
            }
        }
        $status = (string) $this->val($data, ['referral_status', 'referralStatus'], 'Created');
        if (!in_array($status, ['Created', 'Pending'], true)) {
            Response::validation(['referral_status' => 'Invalid referral status.']);
        }
        $this->pdo->beginTransaction();
        try {
            $providedBiteId = (int) $this->val($data, ['animal_bite_id', 'bite_id'], 0);
            $patientId = 0;
            if ($providedBiteId > 0) {
                $biteStmt = $this->pdo->prepare(
                    'SELECT patient_id, purok_id FROM animal_bite_cases WHERE id = ? AND deleted_at IS NULL LIMIT 1'
                );
                $biteStmt->execute([$providedBiteId]);
                $biteRow = $biteStmt->fetch();
                if (!$biteRow || (int) $biteRow['purok_id'] !== $purokId) {
                    Response::validation(['animal_bite_id' => 'The selected animal-bite case is invalid for this referral.']);
                }
                $patientId = (int) $biteRow['patient_id'];
            } else {
                $patientId = $this->createPatient($data, $purokId, 'Referral');
            }
            $code = (string) $this->val($data, ['referral_code', 'code'], '');
            if ($code === '') {
                $code = 'RFL-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(5)));
            }
            $qrToken = bin2hex(random_bytes(32));
            $animalBiteId = (int) $this->val($data, ['animal_bite_id', 'bite_id'], 0);
            if ($animalBiteId <= 0) {
                $biteStmt = $this->pdo->prepare(
                    'SELECT id FROM animal_bite_cases WHERE patient_id = ? AND purok_id = ? AND deleted_at IS NULL ORDER BY id DESC LIMIT 1'
                );
                $biteStmt->execute([$patientId, $purokId]);
                $animalBiteId = (int) ($biteStmt->fetchColumn() ?: 0);
            }
            if ($animalBiteId > 0) {
                $biteCheck = $this->pdo->prepare('SELECT patient_id, purok_id FROM animal_bite_cases WHERE id = ? AND deleted_at IS NULL LIMIT 1');
                $biteCheck->execute([$animalBiteId]);
                $biteRow = $biteCheck->fetch();
                if (!$biteRow || (int) $biteRow['patient_id'] !== $patientId || (int) $biteRow['purok_id'] !== $purokId) {
                    Response::validation(['animal_bite_id' => 'The selected animal-bite case is invalid for this referral.']);
                }
            }
            $stmt = $this->pdo->prepare(
                'INSERT INTO referrals (patient_id, purok_id, animal_bite_id, referral_code, qr_token, patient_type, refer_date, facility, reason,
                                        referral_status, received_date, completed_date, referred_by_user_id,
                                        notes, created_by, updated_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $patientId,
                $purokId,
                $animalBiteId > 0 ? $animalBiteId : null,
                $code,
                $qrToken,
                $this->val($data, ['patient_type', 'patientType']),
                $this->nullableDate($this->val($data, ['refer_date', 'referDate'])),
                $this->val($data, ['facility', 'referredTo']),
                $this->val($data, ['reason']),
                $status,
                $this->nullableDate($this->val($data, ['received_date', 'receivedDate'])),
                $this->nullableDate($this->val($data, ['completed_date', 'completedDate'])),
                $this->resolveReferrer($data),
                $this->val($data, ['notes']),
                (int) $user['id'],
                (int) $user['id'],
            ]);
            $id = (int) $this->pdo->lastInsertId();
            $this->pdo->commit();
            Audit::log((int) $user['id'], 'create', 'referrals', $id, null, $data);
            return $this->get($user, $id);
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function update(array $user, int $id, array $data): array
    {
        $row = $this->get($user, $id);
        $status = (string) $this->val($data, ['referral_status', 'referralStatus'], $row['referral_status']);
        $status = $this->normalizeStatus($status);
        if ($status === '' || !in_array($status, ['Pending','Created','Received','Under Follow-up','Completed','Rejected','Cancelled'], true)) {
            Response::validation(['referral_status' => 'Invalid referral status.']);
        }
        if ($status !== (string) $row['referral_status']) {
            $this->transition($user, $id, $status, $data);
            $row = $this->get($user, $id);
        }
        foreach (['refer_date', 'received_date', 'completed_date'] as $dateKey) {
            $legacyKey = match ($dateKey) {
                'refer_date' => 'referDate',
                'received_date' => 'receivedDate',
                'completed_date' => 'completedDate',
            };
            $dateValue = $this->val($data, [$dateKey, $legacyKey]);
            if ($dateValue !== null && $dateValue !== '' && $this->nullableDate($dateValue) === null) {
                Response::validation([$dateKey => 'Must be a valid date (YYYY-MM-DD).']);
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
                'patient_type' => ['patient_type', 'patientType', 'raw'],
                'refer_date' => ['refer_date', 'referDate', 'nullableDate'],
                'facility' => ['facility', 'referredTo', 'raw'],
                'reason' => ['reason', 'reason', 'raw'],
                'received_date' => ['received_date', 'receivedDate', 'nullableDate'],
                'completed_date' => ['completed_date', 'completedDate', 'nullableDate'],
                'notes' => ['notes', 'notes', 'raw'],
            ];
            foreach ($map as $column => [$keyA, $keyB, $kind]) {
                if (array_key_exists($keyA, $data) || array_key_exists($keyB, $data)) {
                    $v = $this->val($data, [$keyA, $keyB]);
                    $fields[] = "$column = ?";
                    $params[] = $kind === 'nullableDate' ? $this->nullableDate($v) : $v;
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
                $stmt = $this->pdo->prepare('UPDATE referrals SET ' . implode(', ', $fields) . ' WHERE id = ?');
                $stmt->execute($params);
            }
            $this->pdo->commit();
            $oldStatus = (string) $row['referral_status'];
            $newStatus = (string) $this->val($data, ['referral_status', 'referralStatus'], $oldStatus);
            if ($oldStatus !== $newStatus) {
                Audit::log((int) $user['id'], 'referral_status_change', 'referrals', $id,
                    ['referral_status' => $oldStatus],
                    ['referral_status' => $newStatus]);
            } else {
                Audit::log((int) $user['id'], 'update', 'referrals', $id, $row, $data);
            }
            return $this->get($user, $id);
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function delete(array $user, int $id): void
    {
        $row = $this->get($user, $id);
        $this->pdo->prepare('UPDATE referrals SET deleted_at = NOW(), updated_by = ? WHERE id = ?')
            ->execute([(int) $user['id'], $id]);
        Audit::log((int) $user['id'], 'delete', 'referrals', $id, $row, null);
    }
}

<?php
declare(strict_types=1);

/**
 * Audit trail for mutations.
 */
final class Audit
{
    public static function log(?int $userId, string $action, string $entityType, ?int $entityId = null, ?array $old = null, ?array $new = null): void
    {
        try {
            $actorRole = null;
            $recordIdentifier = null;
            if ($userId !== null) {
                $userStmt = Database::pdo()->prepare('SELECT role, username FROM users WHERE id = ? LIMIT 1');
                $userStmt->execute([$userId]);
                $actor = $userStmt->fetch();
                $actorRole = $actor['role'] ?? null;
            }
            $identifierSource = $new ?: $old;
            if (is_array($identifierSource)) {
                foreach (['code', 'patient_code', 'maternal_code', 'referral_code', 'username', 'purok_key'] as $key) {
                    if (!empty($identifierSource[$key])) {
                        $recordIdentifier = (string) $identifierSource[$key];
                        break;
                    }
                }
            }
            if ($recordIdentifier === null && $entityId !== null) {
                $recordIdentifier = (string) $entityId;
            }
            $stmt = Database::pdo()->prepare(
                'INSERT INTO audit_logs (user_id, actor_role, action, entity_type, entity_id, record_identifier, old_value, new_value, ip, user_agent)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $userId,
                $actorRole,
                $action,
                $entityType,
                $entityId,
                $recordIdentifier,
                $old === null ? null : json_encode($old, JSON_UNESCAPED_UNICODE),
                $new === null ? null : json_encode($new, JSON_UNESCAPED_UNICODE),
                Auth::clientIp(),
                Auth::userAgent(),
            ]);
        } catch (Throwable $e) {
            error_log('[audit] ' . $e->getMessage());
        }
    }
}

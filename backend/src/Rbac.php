<?php
declare(strict_types=1);

/**
 * Role-based access control and purok scoping.
 */
final class Rbac
{
    public static function isReceiving(array $user): bool
    {
        return ($user['role'] ?? '') === 'receiving';
    }

    public static function requireReceiving(array $user): void
    {
        if (!self::isReceiving($user) && ($user['role'] ?? '') !== 'admin') {
            Response::forbidden('Receiving-facility access required.');
        }
    }
    /** @return int[] Purok ids the user may access. Admin gets every purok. */
    public static function allowedPurokIds(array $user): array
    {
        if ($user['role'] === 'admin') {
            return array_map('intval', Database::pdo()->query('SELECT id FROM puroks')->fetchAll(PDO::FETCH_COLUMN));
        }
        $stmt = Database::pdo()->prepare('SELECT purok_id FROM bhw_puroks WHERE bhw_id = ?');
        $stmt->execute([(int) $user['id']]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    public static function allowedPurokKeys(array $user): array
    {
        $ids = self::allowedPurokIds($user);
        if ($ids === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $stmt = Database::pdo()->prepare("SELECT purok_key FROM puroks WHERE id IN ($in)");
        $stmt->execute($ids);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    public static function canAccessPurok(array $user, int $purokId): bool
    {
        return in_array($purokId, self::allowedPurokIds($user), true);
    }

    public static function assertPurok(array $user, int $purokId): void
    {
        if (!self::canAccessPurok($user, $purokId)) {
            Response::forbidden('You do not have access to this purok.');
        }
    }

    public static function requireAdmin(array $user): void
    {
        if ($user['role'] !== 'admin') {
            Response::forbidden('Administrator access required.');
        }
    }

    /** Build a safe SQL IN clause and params for scoping a query by purok. */
    public static function scopeClause(array $user, string $column = 'purok_id'): array
    {
        $ids = self::allowedPurokIds($user);
        if ($ids === []) {
            return ['1 = 0', []];
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        return ["$column IN ($in)", $ids];
    }
}

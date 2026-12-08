<?php
declare(strict_types=1);

/**
 * Authentication, server-side sessions, and the user_sessions registry.
 */
final class Auth
{
    private static ?array $cachedUser = null;
    private static bool $resolved = false;
    private static bool $sessionStarted = false;

    public static function cfg(): array
    {
        return $GLOBALS['EBH_CONFIG']['app'];
    }

    public static function startSession(): void
    {
        if (self::$sessionStarted || PHP_SAPI === 'cli') {
            return;
        }
        self::$sessionStarted = true;

        $app = self::cfg();
        $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['SERVER_PORT'] ?? '') === '443')
            || ((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

        session_name($app['session_name'] ?? 'EBH_SESSION');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => ($app['base_path'] ?? '') . '/',
            'domain' => '',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.gc_maxlifetime', (string) ($app['absolute_timeout'] ?? 28800));
        session_start();

        if (empty($_SESSION['csrf'])) {
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
        }
    }

    public static function csrfToken(): string
    {
        self::startSession();
        return $_SESSION['csrf'] ?? '';
    }

    public static function clientIp(): string
    {
        return substr((string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 45);
    }

    public static function userAgent(): string
    {
        return substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
    }

    public static function currentUser(): ?array
    {
        if (self::$resolved) {
            return self::$cachedUser;
        }
        self::$resolved = true;
        self::startSession();
        $userId = $_SESSION['user_id'] ?? null;
        if (!$userId) {
            self::$cachedUser = null;
            return null;
        }

        $app = self::cfg();
        $stmt = Database::pdo()->prepare(
            'SELECT id, username, role, first_name, middle_initial, last_name, contact, dob, status,
                    must_change_password, last_login_at, created_at
             FROM users WHERE id = ? AND deleted_at IS NULL LIMIT 1'
        );
        $stmt->execute([$userId]);
        $user = $stmt->fetch();
        if (!$user || $user['status'] !== 'active') {
            self::destroySession();
            self::$cachedUser = null;
            return null;
        }

        // Validate the DB session registry and enforce idle/absolute timeouts.
        $now = time();
        $created = (int) ($_SESSION['created_at'] ?? 0);
        $last = (int) ($_SESSION['last_activity_at'] ?? 0);
        if (($now - $last) > (int) $app['idle_timeout'] || ($now - $created) > (int) $app['absolute_timeout']) {
            self::destroySession();
            self::$cachedUser = null;
            return null;
        }

        $hash = self::sessionHash();
        $reg = Database::pdo()->prepare(
            'SELECT id, revoked_at, expires_at FROM user_sessions WHERE session_id_hash = ? LIMIT 1'
        );
        $reg->execute([$hash]);
        $row = $reg->fetch();
        if (!$row || $row['revoked_at'] !== null || strtotime((string) $row['expires_at']) < $now) {
            self::destroySession();
            self::$cachedUser = null;
            return null;
        }

        $_SESSION['last_activity_at'] = $now;
        $upd = Database::pdo()->prepare('UPDATE user_sessions SET last_activity_at = NOW() WHERE id = ?');
        $upd->execute([$row['id']]);

        $user['id'] = (int) $user['id'];
        $user['must_change_password'] = (int) $user['must_change_password'];
        self::$cachedUser = $user;
        return $user;
    }

    public static function requireAuth(): array
    {
        $user = self::currentUser();
        if (!$user) {
            Response::error('UNAUTHENTICATED', 'Authentication required.', 401);
        }
        return $user;
    }

    public static function sessionHash(): string
    {
        return hash('sha256', session_id());
    }

    public static function rateLimitExceeded(string $username): bool
    {
        $app = self::cfg();
        $stmt = Database::pdo()->prepare(
            "SELECT COUNT(*) AS c FROM login_attempts
             WHERE username_attempted = ? AND ip = ? AND status = 'failed'
               AND created_at >= (NOW() - INTERVAL ? SECOND)"
        );
        $stmt->execute([$username, self::clientIp(), (int) $app['login_window']]);
        return (int) $stmt->fetch()['c'] >= (int) $app['login_max_attempts'];
    }

    public static function login(string $username, string $password): array
    {
        $username = trim($username);
        $pdo = Database::pdo();
        $ip = self::clientIp();
        $ua = self::userAgent();

        if (self::rateLimitExceeded($username)) {
            Response::error('RATE_LIMITED', 'Too many failed login attempts. Try again later.', 429);
        }

        $stmt = $pdo->prepare('SELECT * FROM users WHERE username = ? AND deleted_at IS NULL LIMIT 1');
        $stmt->execute([$username]);
        $user = $stmt->fetch();

        $ok = $user && password_verify($password, $user['password_hash']);
        if (!$ok || $user['status'] !== 'active') {
            $reason = !$user ? 'unknown_user' : (!$ok ? 'bad_password' : 'inactive');
            $log = $pdo->prepare(
                "INSERT INTO login_attempts (user_id, username_attempted, ip, user_agent, status, failure_reason)
                 VALUES (?, ?, ?, ?, 'failed', ?)"
            );
            $log->execute([$user['id'] ?? null, $username, $ip, $ua, $reason]);
            Response::error('UNAUTHENTICATED', 'Invalid username or password.', 401);
        }

        // Rehash if the algorithm/cost changed.
        if (password_needs_rehash($user['password_hash'], PASSWORD_ARGON2ID)) {
            $upd = $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
            $upd->execute([password_hash($password, PASSWORD_ARGON2ID), $user['id']]);
        }

        self::startSession();
        session_regenerate_id(true);
        $_SESSION = [
            'user_id' => (int) $user['id'],
            'csrf' => bin2hex(random_bytes(32)),
            'created_at' => time(),
            'last_activity_at' => time(),
        ];

        $app = self::cfg();
        $expires = date('Y-m-d H:i:s', time() + (int) $app['absolute_timeout']);
        $reg = $pdo->prepare(
            'INSERT INTO user_sessions (user_id, session_id_hash, ip, user_agent, expires_at)
             VALUES (?, ?, ?, ?, ?)'
        );
        $reg->execute([$user['id'], self::sessionHash(), $ip, $ua, $expires]);

        $pdo->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?')->execute([$user['id']]);
        $pdo->prepare(
            "INSERT INTO login_attempts (user_id, username_attempted, ip, user_agent, status)
             VALUES (?, ?, ?, ?, 'success')"
        )->execute([$user['id'], $username, $ip, $ua]);

        self::$cachedUser = null;
        self::$resolved = false;
        $user = self::currentUser();
        Audit::log((int) $user['id'], 'login', 'session', null, null, null);
        return $user;
    }

    public static function logout(): void
    {
        $user = self::currentUser();
        if ($user) {
            $pdo = Database::pdo();
            $pdo->prepare('UPDATE user_sessions SET revoked_at = NOW() WHERE session_id_hash = ?')
                ->execute([self::sessionHash()]);
            Audit::log((int) $user['id'], 'logout', 'session', null, null, null);
        }
        self::destroySession();
    }

    public static function destroySession(): void
    {
        self::startSession();
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
        }
        session_destroy();
        self::$cachedUser = null;
        self::$resolved = true;
    }

    public static function changePassword(int $userId, string $current, string $new): void
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$userId]);
        $row = $stmt->fetch();
        if (!$row || !password_verify($current, $row['password_hash'])) {
            Response::validation(['current_password' => 'Current password is incorrect.']);
        }
        $pdo->prepare(
            'UPDATE users SET password_hash = ?, must_change_password = 0, password_changed_at = NOW() WHERE id = ?'
        )->execute([password_hash($new, PASSWORD_ARGON2ID), $userId]);
        Audit::log($userId, 'change_password', 'user', $userId);
    }
}

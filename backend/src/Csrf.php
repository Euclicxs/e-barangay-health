<?php
declare(strict_types=1);

/**
 * CSRF protection for state-changing requests.
 */
final class Csrf
{
    public static function verify(): void
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            return;
        }
        $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        if (!is_string($token) || $token === '' || !hash_equals(Auth::csrfToken(), $token)) {
            Response::error('FORBIDDEN', 'Invalid or missing CSRF token.', 403);
        }
    }
}

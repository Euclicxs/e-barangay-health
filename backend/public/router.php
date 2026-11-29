<?php
declare(strict_types=1);

/**
 * Router for PHP's built-in development server.
 * Usage: php -S 127.0.0.1:8081 backend/public/router.php
 */

$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

if (str_starts_with($uri, '/api')) {
    $_SERVER['PATH_INFO'] = $uri;
    require __DIR__ . '/api/index.php';
    return true;
}

if ($uri === '/' || $uri === '/health') {
    header('Location: /api/health');
    return true;
}

http_response_code(404);
header('Content-Type: application/json; charset=utf-8');
echo json_encode(['ok' => false, 'error' => ['code' => 'NOT_FOUND', 'message' => 'Not found']]);
return true;

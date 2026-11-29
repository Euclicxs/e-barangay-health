<?php
/**
 * Bootstraps the backend: autoloading, timezone, error handling, headers.
 * Safe to require from both the API front controller and CLI scripts.
 */

declare(strict_types=1);

$config = require __DIR__ . '/config.php';

date_default_timezone_set($config['app']['timezone'] ?? 'Asia/Manila');

// Autoload backend/src classes (flat + Repositories namespace).
spl_autoload_register(function (string $class) use ($config): void {
    $prefixes = [
        'EBH\\Repositories\\' => __DIR__ . '/Repositories/',
        'EBH\\' => __DIR__ . '/',
    ];
    foreach ($prefixes as $prefix => $dir) {
        if (str_starts_with($class, $prefix)) {
            $short = substr($class, strlen($prefix));
            $file = $dir . str_replace('\\', '/', $short) . '.php';
            if (is_file($file)) {
                require $file;
                return;
            }
        }
    }
    // Bare class names (Database, Response, ...)
    $bare = __DIR__ . '/' . $class . '.php';
    if (is_file($bare)) {
        require $bare;
    }
});

$GLOBALS['EBH_CONFIG'] = $config;

// Never leak stack traces to clients.
ini_set('display_errors', '0');
ini_set('log_errors', '1');
$logDir = dirname(__DIR__) . '/logs';
if (!is_dir($logDir)) {
    @mkdir($logDir, 0775, true);
}
ini_set('error_log', $logDir . '/app.log');
error_reporting(E_ALL);

set_exception_handler(function (Throwable $e): void {
    error_log('[uncaught] ' . $e->getMessage() . "\n" . $e->getTraceAsString());
    if (PHP_SAPI !== 'cli' && !headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'ok' => false,
            'error' => [
                'code' => 'SERVER_ERROR',
                'message' => 'An unexpected server error occurred.',
                'details' => new stdClass(),
            ],
        ]);
    } else {
        fwrite(STDERR, '[error] ' . $e->getMessage() . PHP_EOL);
        exit(1);
    }
});

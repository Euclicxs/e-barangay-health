<?php
declare(strict_types=1);

/**
 * JSON response envelope helpers.
 */
final class Response
{
    public static function json(mixed $data, int $status = 200, array $meta = []): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        $payload = ['ok' => $status < 400, 'data' => $data];
        if ($meta !== []) {
            $payload['meta'] = $meta;
        }
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    public static function ok(mixed $data = null, array $meta = []): never
    {
        if ($data === null) {
            $data = new stdClass();
        }
        self::json($data, 200, $meta);
    }

    public static function created(mixed $data): never
    {
        self::json($data, 201);
    }

    public static function error(string $code, string $message, int $status, array $details = []): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        echo json_encode([
            'ok' => false,
            'error' => [
                'code' => $code,
                'message' => $message,
                'details' => $details === [] ? new stdClass() : $details,
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    public static function notFound(string $message = 'Resource not found.'): never
    {
        self::error('NOT_FOUND', $message, 404);
    }

    public static function forbidden(string $message = 'You do not have access to this resource.'): never
    {
        self::error('FORBIDDEN', $message, 403);
    }

    public static function validation(array $details, string $message = 'The given data was invalid.'): never
    {
        self::error('VALIDATION_ERROR', $message, 422, $details);
    }

    public static function duplicate(string $message = 'A record with these values already exists.'): never
    {
        self::error('DUPLICATE', $message, 409);
    }
}

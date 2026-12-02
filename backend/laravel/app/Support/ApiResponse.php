<?php

namespace App\Support;

use Illuminate\Http\JsonResponse;

final class ApiResponse
{
    public static function success(mixed $data, array $meta = []): JsonResponse
    {
        $payload = [
            'ok' => true,
            'data' => $data,
        ];

        if ($meta !== []) {
            $payload['meta'] = $meta;
        }

        return response()->json($payload)->header('X-Content-Type-Options', 'nosniff');
    }

    public static function error(string $code, string $message, int $status, array $details = []): JsonResponse
    {
        return response()->json([
            'ok' => false,
            'error' => [
                'code' => $code,
                'message' => $message,
                'details' => $details === [] ? new \stdClass : $details,
            ],
        ], $status)->header('X-Content-Type-Options', 'nosniff');
    }

    public static function validation(array $messages): JsonResponse
    {
        $details = [];
        foreach ($messages as $field => $fieldMessages) {
            $details[$field] = $fieldMessages[0] ?? 'Invalid value.';
        }

        return self::error('VALIDATION_ERROR', 'The given data was invalid.', 422, $details);
    }
}

<?php

namespace App\Support;

use Illuminate\Http\JsonResponse;

final class ApiResponse
{
    public static function success(mixed $data): JsonResponse
    {
        return response()->json([
            'ok' => true,
            'data' => $data,
        ])->header('X-Content-Type-Options', 'nosniff');
    }

    public static function error(string $code, string $message, int $status, array $details = []): JsonResponse
    {
        return response()->json([
            'ok' => false,
            'error' => [
                'code' => $code,
                'message' => $message,
                'details' => $details === [] ? new \stdClass() : $details,
            ],
        ], $status)->header('X-Content-Type-Options', 'nosniff');
    }
}

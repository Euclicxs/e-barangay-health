<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BootstrapController;
use App\Http\Middleware\AuthenticateApiSession;
use Illuminate\Support\Facades\Route;

Route::get('/health', function () {
    return response()->json([
        'ok' => true,
        'service' => 'laravel',
    ]);
});

Route::middleware('web')->group(function (): void {
    Route::post('/auth/login', [AuthController::class, 'login'])->name('api.auth.login');

    Route::middleware(AuthenticateApiSession::class)->group(function (): void {
        Route::get('/auth/me', [AuthController::class, 'me'])->name('api.auth.me');
        Route::get('/bootstrap', BootstrapController::class)->name('api.bootstrap');
        Route::post('/auth/logout', [AuthController::class, 'logout'])->name('api.auth.logout');
        Route::post('/auth/change-password', [AuthController::class, 'changePassword'])
            ->name('api.auth.password.update');
    });
});

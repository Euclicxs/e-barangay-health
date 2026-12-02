<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BootstrapController;
use App\Http\Controllers\Api\PurokController;
use App\Http\Controllers\Api\UserController;
use App\Http\Middleware\AuthenticateApiSession;
use App\Http\Middleware\RequireAdmin;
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

        Route::get('/puroks', [PurokController::class, 'index'])->name('api.puroks.index');
        Route::get('/puroks/{id}', [PurokController::class, 'show'])
            ->whereNumber('id')
            ->name('api.puroks.show');

        Route::middleware(RequireAdmin::class)->group(function (): void {
            Route::get('/users', [UserController::class, 'index'])->name('api.users.index');
            Route::post('/users', [UserController::class, 'store'])->name('api.users.store');
            Route::get('/users/{id}', [UserController::class, 'show'])
                ->whereNumber('id')
                ->name('api.users.show');
            Route::put('/users/{id}', [UserController::class, 'update'])
                ->whereNumber('id')
                ->name('api.users.update');
            Route::delete('/users/{id}', [UserController::class, 'destroy'])
                ->whereNumber('id')
                ->name('api.users.destroy');
            Route::post('/users/{id}/reset-password', [UserController::class, 'resetPassword'])
                ->whereNumber('id')
                ->name('api.users.password.reset');
            Route::put('/users/{id}/status', [UserController::class, 'setStatus'])
                ->whereNumber('id')
                ->name('api.users.status');

            Route::post('/puroks', [PurokController::class, 'store'])->name('api.puroks.store');
            Route::put('/puroks/{id}', [PurokController::class, 'update'])
                ->whereNumber('id')
                ->name('api.puroks.update');
            Route::delete('/puroks/{id}', [PurokController::class, 'destroy'])
                ->whereNumber('id')
                ->name('api.puroks.destroy');
        });
    });
});

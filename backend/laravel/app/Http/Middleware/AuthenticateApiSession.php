<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\ApiResponse;
use Carbon\Carbon;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateApiSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $guard = Auth::guard('web');
        $user = $guard->user();
        $sessionHash = hash('sha256', $request->session()->getId());
        $registry = DB::table('user_sessions')
            ->where('session_id_hash', $sessionHash)
            ->first();

        if (!$user instanceof User || $user->status !== 'active' || !$registry || $registry->revoked_at !== null) {
            return $this->endSession($request, $sessionHash);
        }

        $now = now();
        $createdAt = Carbon::parse($registry->created_at);
        $lastActivityAt = Carbon::parse($registry->last_activity_at);
        $idleExpired = $now->getTimestamp() - $lastActivityAt->getTimestamp()
            > config('ebh.session.idle_timeout_seconds');
        $absoluteExpired = $now->getTimestamp() - $createdAt->getTimestamp()
            > config('ebh.session.absolute_timeout_seconds');
        $registryExpired = Carbon::parse($registry->expires_at)->lessThanOrEqualTo($now);

        if ($idleExpired || $absoluteExpired || $registryExpired) {
            return $this->endSession($request, $sessionHash);
        }

        DB::table('user_sessions')
            ->where('id', $registry->id)
            ->update(['last_activity_at' => $now]);

        if (
            $user->must_change_password
            && !$request->routeIs('api.auth.me', 'api.auth.password.update', 'api.auth.logout')
        ) {
            return ApiResponse::error(
                'FORBIDDEN',
                'You must change your password before continuing.',
                403,
                ['reason' => 'PASSWORD_CHANGE_REQUIRED'],
            );
        }

        if (!in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            $provided = $request->header('X-CSRF-Token');
            $expected = $request->session()->get('csrf');

            if (!is_string($provided) || !is_string($expected) || $provided === '' || !hash_equals($expected, $provided)) {
                return ApiResponse::error('FORBIDDEN', 'Invalid or missing CSRF token.', 403);
            }
        }

        return $next($request);
    }

    private function endSession(Request $request, string $sessionHash): Response
    {
        DB::table('user_sessions')
            ->where('session_id_hash', $sessionHash)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return ApiResponse::error('UNAUTHENTICATED', 'Authentication required.', 401);
    }
}

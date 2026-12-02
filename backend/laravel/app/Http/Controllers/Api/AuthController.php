<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

class AuthController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'username' => ['required', 'string', 'max:64'],
            'password' => ['required', 'string'],
        ]);

        if ($validator->fails()) {
            return $this->validationError($validator->errors()->messages());
        }

        $username = trim($validator->validated()['username']);
        $password = $validator->validated()['password'];
        $ip = substr((string) $request->ip(), 0, 45);
        $userAgent = substr((string) $request->userAgent(), 0, 255);
        $windowStart = now()->subSeconds(config('ebh.login.window_seconds'));

        $failedAttempts = DB::table('login_attempts')
            ->where('username_attempted', $username)
            ->where('ip', $ip)
            ->where('status', 'failed')
            ->where('created_at', '>=', $windowStart)
            ->count();

        if ($failedAttempts >= config('ebh.login.max_attempts')) {
            return ApiResponse::error('RATE_LIMITED', 'Too many failed login attempts. Try again later.', 429);
        }

        $user = User::query()->where('username', $username)->first();
        $passwordValid = $user !== null && Hash::check($password, $user->password_hash);

        if (!$passwordValid || $user->status !== 'active') {
            $reason = $user === null ? 'unknown_user' : (!$passwordValid ? 'bad_password' : 'inactive');
            DB::table('login_attempts')->insert([
                'user_id' => $user?->id,
                'username_attempted' => $username,
                'ip' => $ip,
                'user_agent' => $userAgent,
                'status' => 'failed',
                'failure_reason' => $reason,
                'created_at' => now(),
            ]);

            return ApiResponse::error('UNAUTHENTICATED', 'Invalid username or password.', 401);
        }

        if (Hash::needsRehash($user->password_hash)) {
            $user->forceFill(['password_hash' => Hash::make($password)])->save();
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $request->session()->put('csrf', bin2hex(random_bytes(32)));

        $now = now();
        $sessionHash = hash('sha256', $request->session()->getId());

        DB::transaction(function () use ($user, $username, $ip, $userAgent, $now, $sessionHash): void {
            DB::table('user_sessions')->insert([
                'user_id' => $user->id,
                'session_id_hash' => $sessionHash,
                'ip' => $ip,
                'user_agent' => $userAgent,
                'created_at' => $now,
                'last_activity_at' => $now,
                'expires_at' => $now->copy()->addSeconds(config('ebh.session.absolute_timeout_seconds')),
            ]);

            DB::table('users')->where('id', $user->id)->update(['last_login_at' => $now]);
            DB::table('login_attempts')->insert([
                'user_id' => $user->id,
                'username_attempted' => $username,
                'ip' => $ip,
                'user_agent' => $userAgent,
                'status' => 'success',
                'created_at' => $now,
            ]);

            $this->writeAudit($user, 'login', 'session', null, $ip, $userAgent, $now);
        });

        return ApiResponse::success($this->publicUser($user));
    }

    public function me(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = Auth::guard('web')->user();
        $userData = $this->publicUser($user);

        if ($user->role === 'admin') {
            $userData['assignedPuroks'] = DB::table('puroks')->orderBy('name')->pluck('purok_key')->all();
        } else {
            $userData['assignedPuroks'] = DB::table('bhw_puroks')
                ->join('puroks', 'puroks.id', '=', 'bhw_puroks.purok_id')
                ->where('bhw_puroks.bhw_id', $user->id)
                ->orderBy('puroks.name')
                ->pluck('puroks.purok_key')
                ->all();
        }

        return ApiResponse::success([
            'user' => $userData,
            'csrf' => $request->session()->get('csrf'),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = Auth::guard('web')->user();
        $ip = substr((string) $request->ip(), 0, 45);
        $userAgent = substr((string) $request->userAgent(), 0, 255);
        $sessionHash = hash('sha256', $request->session()->getId());
        $now = now();

        DB::transaction(function () use ($user, $sessionHash, $ip, $userAgent, $now): void {
            DB::table('user_sessions')
                ->where('session_id_hash', $sessionHash)
                ->whereNull('revoked_at')
                ->update(['revoked_at' => $now]);

            $this->writeAudit($user, 'logout', 'session', null, $ip, $userAgent, $now);
        });

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return ApiResponse::success(['logged_out' => true]);
    }

    public function changePassword(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'current_password' => ['required', 'string'],
            'new_password' => ['required', 'string'],
        ]);

        if ($validator->fails()) {
            return $this->validationError($validator->errors()->messages());
        }

        /** @var User $user */
        $user = Auth::guard('web')->user();
        $data = $validator->validated();

        if (mb_strlen($data['new_password']) < 8) {
            return ApiResponse::error(
                'VALIDATION_ERROR',
                'The given data was invalid.',
                422,
                ['new_password' => 'New password must be at least 8 characters.'],
            );
        }

        if (!Hash::check($data['current_password'], $user->password_hash)) {
            return ApiResponse::error(
                'VALIDATION_ERROR',
                'The given data was invalid.',
                422,
                ['current_password' => 'Current password is incorrect.'],
            );
        }

        $ip = substr((string) $request->ip(), 0, 45);
        $userAgent = substr((string) $request->userAgent(), 0, 255);
        $now = now();

        DB::transaction(function () use ($user, $data, $ip, $userAgent, $now): void {
            $user->forceFill([
                'password_hash' => Hash::make($data['new_password']),
                'must_change_password' => false,
                'password_changed_at' => $now,
            ])->save();

            $this->writeAudit($user, 'change_password', 'user', $user->id, $ip, $userAgent, $now);
        });

        return ApiResponse::success(['changed' => true]);
    }

    private function publicUser(User $user): array
    {
        return [
            'id' => (int) $user->id,
            'username' => $user->username,
            'role' => $user->role,
            'firstName' => $user->first_name,
            'middleInitial' => $user->middle_initial,
            'lastName' => $user->last_name,
            'fullName' => trim($user->first_name . ' ' . ($user->middle_initial ? $user->middle_initial . '. ' : '') . $user->last_name),
            'mustChangePassword' => (bool) $user->must_change_password,
        ];
    }

    private function validationError(array $messages): JsonResponse
    {
        $details = [];
        foreach ($messages as $field => $fieldMessages) {
            $details[$field] = $fieldMessages[0] ?? 'Invalid value.';
        }

        return ApiResponse::error('VALIDATION_ERROR', 'The given data was invalid.', 422, $details);
    }

    private function writeAudit(
        User $user,
        string $action,
        string $entityType,
        ?int $entityId,
        string $ip,
        string $userAgent,
        \DateTimeInterface $createdAt,
    ): void {
        DB::table('audit_logs')->insert([
            'user_id' => $user->id,
            'actor_role' => $user->role,
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'record_identifier' => $entityId === null ? null : (string) $entityId,
            'old_value' => null,
            'new_value' => null,
            'ip' => $ip,
            'user_agent' => $userAgent,
            'created_at' => $createdAt,
        ]);
    }
}

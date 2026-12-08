<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\ApiResponse;
use App\Support\AuditLogger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class UserController extends Controller
{
    public function __construct(private readonly AuditLogger $auditLogger) {}

    public function index(Request $request): JsonResponse
    {
        $validator = Validator::make($request->query(), [
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'q' => ['sometimes', 'string', 'max:120'],
            'role' => ['sometimes', 'in:admin,bhw,receiving,all'],
            'status' => ['sometimes', 'in:active,inactive,all'],
        ]);

        if ($validator->fails()) {
            return ApiResponse::validation($validator->errors()->messages());
        }

        $filters = $validator->validated();
        $page = (int) ($filters['page'] ?? 1);
        $perPage = (int) ($filters['per_page'] ?? $filters['limit'] ?? 25);
        $query = DB::table('users')->whereNull('deleted_at');

        if (isset($filters['role']) && $filters['role'] !== 'all') {
            $query->where('role', $filters['role']);
        }
        if (isset($filters['status']) && $filters['status'] !== 'all') {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['q'])) {
            $search = '%'.$filters['q'].'%';
            $query->where(function ($subquery) use ($search): void {
                $subquery->where('username', 'like', $search)
                    ->orWhere('first_name', 'like', $search)
                    ->orWhere('middle_initial', 'like', $search)
                    ->orWhere('last_name', 'like', $search)
                    ->orWhere('contact', 'like', $search);
            });
        }

        $total = (clone $query)->count();
        $rows = $query
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->orderBy('id')
            ->offset(($page - 1) * $perPage)
            ->limit($perPage)
            ->get();

        return ApiResponse::success(
            $rows->map(fn (object $row): array => $this->present($row))->all(),
            [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => max(1, (int) ceil($total / $perPage)),
            ],
        );
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->normalizeInput($request->all());
        $data['first_name'] = trim((string) ($data['first_name'] ?? ''));
        $data['last_name'] = trim((string) ($data['last_name'] ?? ''));
        if (array_key_exists('username', $data) && $data['username'] !== null) {
            $data['username'] = trim((string) $data['username']);
        }

        $validator = Validator::make($data, [
            'first_name' => ['required', 'string', 'max:100'],
            'middle_initial' => ['nullable', 'string', 'max:10'],
            'last_name' => ['required', 'string', 'max:100'],
            'contact' => ['nullable', 'string', 'max:30'],
            'dob' => ['nullable', 'date_format:Y-m-d'],
            'username' => ['nullable', 'string', 'max:64'],
            'password' => ['nullable', 'string', 'min:8'],
            'role' => ['sometimes', 'in:admin,bhw,receiving'],
            'status' => ['sometimes', 'in:active,inactive'],
            'receiving_facility' => ['nullable', 'string', 'max:255'],
            'assigned_puroks' => ['sometimes', 'array'],
            'assigned_puroks.*' => ['integer', 'distinct', 'exists:puroks,id'],
        ]);

        if ($validator->fails()) {
            return ApiResponse::validation($validator->errors()->messages());
        }

        $data = $validator->validated();
        $role = $data['role'] ?? 'bhw';
        $status = $data['status'] ?? 'active';
        $facility = trim((string) ($data['receiving_facility'] ?? ''));
        if ($role === 'receiving' && $facility === '') {
            return ApiResponse::validation([
                'receiving_facility' => ['Receiving-facility name is required for receiving users.'],
            ]);
        }

        $username = ($data['username'] ?? null) ?: $this->generatedUsername($data['first_name'], $data['last_name']);
        $password = ($data['password'] ?? null) ?: $this->generatedPassword($data['first_name'], $data['last_name']);
        if ($username === '') {
            return ApiResponse::validation([
                'username' => ['A username must be provided when one cannot be generated from the name.'],
            ]);
        }
        if (mb_strlen($password) < 8) {
            return ApiResponse::validation([
                'password' => ['The generated password must be at least 8 characters.'],
            ]);
        }
        if (DB::table('users')->where('username', $username)->exists()) {
            return ApiResponse::error('DUPLICATE', 'Username already exists.', 409);
        }

        /** @var User $actor */
        $actor = auth()->guard('web')->user();

        try {
            $userId = DB::transaction(function () use ($data, $role, $status, $facility, $username, $password, $actor, $request): int {
                $now = now();
                $userId = (int) DB::table('users')->insertGetId([
                    'username' => $username,
                    'password_hash' => password_hash($password, PASSWORD_ARGON2ID),
                    'role' => $role,
                    'first_name' => $data['first_name'],
                    'middle_initial' => $data['middle_initial'] ?? null,
                    'last_name' => $data['last_name'],
                    'contact' => $data['contact'] ?? null,
                    'dob' => $data['dob'] ?? null,
                    'receiving_facility' => $role === 'receiving' ? $facility : null,
                    'status' => $status,
                    'must_change_password' => false,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                if (array_key_exists('assigned_puroks', $data)) {
                    $this->syncPuroks($actor, $userId, $data['assigned_puroks'], $request);
                }

                $this->auditLogger->write(
                    $actor,
                    'create',
                    'users',
                    $userId,
                    null,
                    ['username' => $username, 'role' => $role],
                    $request,
                );

                return $userId;
            });
        } catch (UniqueConstraintViolationException) {
            return ApiResponse::error('DUPLICATE', 'Username already exists.', 409);
        }

        return ApiResponse::success($this->findPresented($userId))->setStatusCode(201);
    }

    public function show(int $id): JsonResponse
    {
        $user = DB::table('users')->where('id', $id)->whereNull('deleted_at')->first();
        if (! $user) {
            return ApiResponse::error('NOT_FOUND', 'User not found.', 404);
        }

        return ApiResponse::success($this->present($user));
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $user = DB::table('users')->where('id', $id)->whereNull('deleted_at')->first();
        if (! $user) {
            return ApiResponse::error('NOT_FOUND', 'User not found.', 404);
        }

        $data = $this->normalizeInput($request->all());
        if (array_key_exists('first_name', $data)) {
            $data['first_name'] = trim((string) $data['first_name']);
        }
        if (array_key_exists('last_name', $data)) {
            $data['last_name'] = trim((string) $data['last_name']);
        }

        $validator = Validator::make($data, [
            'first_name' => ['sometimes', 'required', 'string', 'max:100'],
            'middle_initial' => ['sometimes', 'nullable', 'string', 'max:10'],
            'last_name' => ['sometimes', 'required', 'string', 'max:100'],
            'contact' => ['sometimes', 'nullable', 'string', 'max:30'],
            'dob' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'role' => ['sometimes', 'in:admin,bhw,receiving'],
            'status' => ['sometimes', 'in:active,inactive'],
            'receiving_facility' => ['sometimes', 'nullable', 'string', 'max:255'],
            'assigned_puroks' => ['sometimes', 'array'],
            'assigned_puroks.*' => ['integer', 'distinct', 'exists:puroks,id'],
        ]);

        if ($validator->fails()) {
            return ApiResponse::validation($validator->errors()->messages());
        }

        $data = $validator->validated();
        $finalRole = $data['role'] ?? $user->role;
        $facility = trim((string) ($data['receiving_facility'] ?? $user->receiving_facility ?? ''));
        if ($finalRole === 'receiving' && $facility === '') {
            return ApiResponse::validation([
                'receiving_facility' => ['Receiving-facility name is required for receiving users.'],
            ]);
        }

        $changes = [];
        foreach (['first_name', 'middle_initial', 'last_name', 'contact', 'dob', 'role', 'status'] as $field) {
            if (array_key_exists($field, $data)) {
                $changes[$field] = $data[$field];
            }
        }
        if (array_key_exists('receiving_facility', $data) || array_key_exists('role', $data)) {
            $changes['receiving_facility'] = $finalRole === 'receiving' ? $facility : null;
        }

        /** @var User $actor */
        $actor = auth()->guard('web')->user();
        DB::transaction(function () use ($id, $user, $data, $changes, $actor, $request): void {
            if ($changes !== []) {
                $changes['updated_at'] = now();
                DB::table('users')->where('id', $id)->update($changes);
            }

            if (array_key_exists('assigned_puroks', $data)) {
                $this->syncPuroks($actor, $id, $data['assigned_puroks'], $request);
            }

            $updated = DB::table('users')->where('id', $id)->first();
            if (($data['status'] ?? null) === 'inactive') {
                $this->revokeSessions($id);
            }

            $this->auditLogger->write(
                $actor,
                'update',
                'users',
                $id,
                $this->present($user),
                $this->present($updated),
                $request,
            );
        });

        return ApiResponse::success($this->findPresented($id));
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        /** @var User $actor */
        $actor = auth()->guard('web')->user();
        if ((int) $actor->id === $id) {
            return ApiResponse::validation(['id' => ['You cannot delete your own account.']]);
        }

        $user = DB::table('users')->where('id', $id)->whereNull('deleted_at')->first();
        if (! $user) {
            return ApiResponse::error('NOT_FOUND', 'User not found.', 404);
        }

        DB::transaction(function () use ($id, $user, $actor, $request): void {
            DB::table('users')->where('id', $id)->update([
                'status' => 'inactive',
                'deleted_at' => now(),
                'updated_at' => now(),
            ]);
            $this->revokeSessions($id);
            $this->auditLogger->write($actor, 'delete', 'users', $id, $this->present($user), null, $request);
        });

        return ApiResponse::success(['deleted' => true]);
    }

    public function setStatus(Request $request, int $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'status' => ['required', 'in:active,inactive'],
        ]);
        if ($validator->fails()) {
            return ApiResponse::validation($validator->errors()->messages());
        }

        $user = DB::table('users')->where('id', $id)->whereNull('deleted_at')->first();
        if (! $user) {
            return ApiResponse::error('NOT_FOUND', 'User not found.', 404);
        }

        $status = $validator->validated()['status'];
        /** @var User $actor */
        $actor = auth()->guard('web')->user();
        DB::transaction(function () use ($id, $user, $status, $actor, $request): void {
            DB::table('users')->where('id', $id)->update([
                'status' => $status,
                'updated_at' => now(),
            ]);
            if ($status === 'inactive') {
                $this->revokeSessions($id);
            }
            $this->auditLogger->write(
                $actor,
                'status',
                'users',
                $id,
                $this->present($user),
                ['status' => $status],
                $request,
            );
        });

        return ApiResponse::success($this->findPresented($id));
    }

    public function resetPassword(Request $request, int $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'password' => ['sometimes', 'nullable', 'string', 'min:8'],
        ]);
        if ($validator->fails()) {
            return ApiResponse::validation($validator->errors()->messages());
        }

        $user = DB::table('users')->where('id', $id)->whereNull('deleted_at')->first();
        if (! $user) {
            return ApiResponse::error('NOT_FOUND', 'User not found.', 404);
        }

        $password = $validator->validated()['password']
            ?? $this->generatedPassword($user->first_name, $user->last_name);
        if (mb_strlen($password) < 8) {
            return ApiResponse::validation([
                'password' => ['The generated password must be at least 8 characters.'],
            ]);
        }

        /** @var User $actor */
        $actor = auth()->guard('web')->user();
        DB::transaction(function () use ($id, $password, $actor, $request): void {
            DB::table('users')->where('id', $id)->update([
                'password_hash' => password_hash($password, PASSWORD_ARGON2ID),
                'must_change_password' => false,
                'password_changed_at' => now(),
                'updated_at' => now(),
            ]);
            $this->revokeSessions($id);
            $this->auditLogger->write(
                $actor,
                'reset_password',
                'users',
                $id,
                null,
                ['must_change_password' => false],
                $request,
            );
        });

        return ApiResponse::success($this->findPresented($id));
    }

    private function normalizeInput(array $input): array
    {
        $normalized = [];
        $aliases = [
            'first_name' => ['firstName', 'first_name'],
            'middle_initial' => ['middleInitial', 'middle_initial'],
            'last_name' => ['lastName', 'last_name'],
            'contact' => ['contact'],
            'dob' => ['dob'],
            'username' => ['username'],
            'password' => ['password'],
            'role' => ['role'],
            'status' => ['status'],
            'receiving_facility' => ['receivingFacility', 'receiving_facility'],
            'assigned_puroks' => ['assignedPuroks', 'assigned_puroks'],
        ];

        foreach ($aliases as $field => $keys) {
            foreach ($keys as $key) {
                if (array_key_exists($key, $input)) {
                    $normalized[$field] = $input[$key];
                    break;
                }
            }
        }

        return $normalized;
    }

    private function generatedUsername(string $firstName, string $lastName): string
    {
        return strtolower(
            preg_replace('/[^a-z0-9]/i', '', $firstName)
            .preg_replace('/[^a-z0-9]/i', '', $lastName),
        );
    }

    private function generatedPassword(string $firstName, string $lastName): string
    {
        return strtolower(preg_replace('/[^a-z0-9]/i', '', $firstName.$lastName)).'123';
    }

    private function findPresented(int $id): array
    {
        $user = DB::table('users')->where('id', $id)->first();

        return $this->present($user);
    }

    private function present(object $user): array
    {
        $assignedPuroks = DB::table('bhw_puroks as bp')
            ->join('puroks as p', 'p.id', '=', 'bp.purok_id')
            ->where('bp.bhw_id', $user->id)
            ->orderBy('p.name')
            ->get(['p.id', 'p.purok_key', 'p.name'])
            ->map(static fn (object $purok): array => [
                'id' => (int) $purok->id,
                'purok_key' => $purok->purok_key,
                'name' => $purok->name,
            ])->all();

        return [
            'id' => (int) $user->id,
            'username' => $user->username,
            'role' => $user->role,
            'first_name' => $user->first_name,
            'middle_initial' => $user->middle_initial,
            'last_name' => $user->last_name,
            'full_name' => trim(
                $user->first_name.' '.($user->middle_initial ? $user->middle_initial.'. ' : '').$user->last_name,
            ),
            'contact' => $user->contact,
            'dob' => $user->dob,
            'receiving_facility' => $user->receiving_facility,
            'status' => $user->status,
            'must_change_password' => (bool) $user->must_change_password,
            'last_login_at' => $user->last_login_at,
            'created_at' => $user->created_at,
            'updated_at' => $user->updated_at,
            'assigned_puroks' => $assignedPuroks,
        ];
    }

    private function syncPuroks(User $actor, int $userId, array $purokIds, Request $request): void
    {
        $oldIds = DB::table('bhw_puroks')
            ->where('bhw_id', $userId)
            ->orderBy('purok_id')
            ->pluck('purok_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
        $newIds = array_values(array_unique(array_map('intval', $purokIds)));
        sort($oldIds);
        sort($newIds);

        if ($oldIds === $newIds) {
            return;
        }

        DB::table('bhw_puroks')->where('bhw_id', $userId)->delete();
        foreach ($newIds as $purokId) {
            DB::table('bhw_puroks')->insert([
                'bhw_id' => $userId,
                'purok_id' => $purokId,
            ]);
        }

        $this->auditLogger->write(
            $actor,
            'purok_assignment_change',
            'users',
            $userId,
            ['purok_ids' => $oldIds],
            ['purok_ids' => $newIds],
            $request,
        );
    }

    private function revokeSessions(int $userId): void
    {
        DB::table('user_sessions')
            ->where('user_id', $userId)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\ApiResponse;
use App\Support\AuditLogger;
use App\Support\PurokAccess;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

class PurokController extends Controller
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly PurokAccess $purokAccess,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validator = Validator::make($request->query(), [
            'q' => ['sometimes', 'string', 'max:120'],
        ]);
        if ($validator->fails()) {
            return ApiResponse::validation($validator->errors()->messages());
        }

        /** @var User $user */
        $user = auth()->guard('web')->user();
        $query = DB::table('puroks')->whereIn('id', $this->purokAccess->idsFor($user));
        $search = trim((string) ($validator->validated()['q'] ?? ''));
        if ($search !== '') {
            $like = '%'.$search.'%';
            $query->where(function ($subquery) use ($like): void {
                $subquery->where('name', 'like', $like)->orWhere('purok_key', 'like', $like);
            });
        }

        $rows = $query->orderBy('name')->get();

        return ApiResponse::success(
            $rows->map(fn (object $purok): array => $this->present($purok))->all(),
            ['total' => $rows->count()],
        );
    }

    public function show(int $id): JsonResponse
    {
        $purok = DB::table('puroks')->where('id', $id)->first();
        if (! $purok) {
            return ApiResponse::error('NOT_FOUND', 'Purok not found.', 404);
        }

        /** @var User $user */
        $user = auth()->guard('web')->user();
        if (! $this->purokAccess->contains($user, $id)) {
            return ApiResponse::error('FORBIDDEN', 'You do not have access to this Purok.', 403);
        }

        return ApiResponse::success($this->present($purok));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->normalizeInput($request->all());
        if (isset($data['name'])) {
            $data['name'] = trim((string) $data['name']);
        }
        if (isset($data['purok_key'])) {
            $data['purok_key'] = trim((string) $data['purok_key']);
        }

        $validator = Validator::make($data, [
            'name' => ['required', 'string', 'max:120'],
            'purok_key' => ['nullable', 'string', 'max:64'],
            'households' => ['sometimes', 'integer', 'min:0', 'max:2147483647'],
            'status' => ['sometimes', 'in:active,inactive'],
        ]);
        if ($validator->fails()) {
            return ApiResponse::validation($validator->errors()->messages());
        }

        $data = $validator->validated();
        $name = $data['name'];
        $key = ($data['purok_key'] ?? null) ?: strtolower(preg_replace('/[^a-z0-9]/i', '', $name));
        if ($key === '') {
            return ApiResponse::validation(['purok_key' => ['A Purok key could not be generated from this name.']]);
        }
        if (DB::table('puroks')->where('purok_key', $key)->exists()) {
            return ApiResponse::error('DUPLICATE', 'A Purok with this key already exists.', 409);
        }

        /** @var User $actor */
        $actor = auth()->guard('web')->user();
        try {
            $id = DB::transaction(function () use ($data, $name, $key, $actor, $request): int {
                $now = now();
                $id = (int) DB::table('puroks')->insertGetId([
                    'purok_key' => $key,
                    'name' => $name,
                    'households' => $data['households'] ?? 0,
                    'status' => $data['status'] ?? 'active',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $this->auditLogger->write(
                    $actor,
                    'create',
                    'puroks',
                    $id,
                    null,
                    ['purok_key' => $key, 'name' => $name],
                    $request,
                );

                return $id;
            });
        } catch (UniqueConstraintViolationException) {
            return ApiResponse::error('DUPLICATE', 'A Purok with this key already exists.', 409);
        }

        $purok = DB::table('puroks')->where('id', $id)->first();

        return ApiResponse::success($this->present($purok))->setStatusCode(201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $purok = DB::table('puroks')->where('id', $id)->first();
        if (! $purok) {
            return ApiResponse::error('NOT_FOUND', 'Purok not found.', 404);
        }

        $data = $this->normalizeInput($request->all());
        if (array_key_exists('name', $data)) {
            $data['name'] = trim((string) $data['name']);
        }
        if (array_key_exists('purok_key', $data)) {
            $data['purok_key'] = trim((string) $data['purok_key']);
        }

        $validator = Validator::make($data, [
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'purok_key' => ['sometimes', 'required', 'string', 'max:64'],
            'households' => ['sometimes', 'integer', 'min:0', 'max:2147483647'],
            'status' => ['sometimes', 'in:active,inactive'],
        ]);
        if ($validator->fails()) {
            return ApiResponse::validation($validator->errors()->messages());
        }

        $data = $validator->validated();
        if (
            isset($data['purok_key'])
            && DB::table('puroks')->where('purok_key', $data['purok_key'])->where('id', '<>', $id)->exists()
        ) {
            return ApiResponse::error('DUPLICATE', 'A Purok with this key already exists.', 409);
        }

        $changes = [];
        foreach (['name', 'purok_key', 'households', 'status'] as $field) {
            if (array_key_exists($field, $data)) {
                $changes[$field] = $data[$field];
            }
        }
        if ($changes !== []) {
            $changes['updated_at'] = now();
        }

        /** @var User $actor */
        $actor = auth()->guard('web')->user();
        try {
            DB::transaction(function () use ($id, $changes, $purok, $actor, $request): void {
                if ($changes !== []) {
                    DB::table('puroks')->where('id', $id)->update($changes);
                }
                $updated = DB::table('puroks')->where('id', $id)->first();
                $this->auditLogger->write(
                    $actor,
                    'update',
                    'puroks',
                    $id,
                    $this->basicValues($purok),
                    $this->basicValues($updated),
                    $request,
                );
            });
        } catch (UniqueConstraintViolationException) {
            return ApiResponse::error('DUPLICATE', 'A Purok with this key already exists.', 409);
        }

        $updated = DB::table('puroks')->where('id', $id)->first();

        return ApiResponse::success($this->present($updated));
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $purok = DB::table('puroks')->where('id', $id)->first();
        if (! $purok) {
            return ApiResponse::error('NOT_FOUND', 'Purok not found.', 404);
        }

        foreach (['patients', 'children', 'maternal_records', 'animal_bite_cases', 'referrals', 'follow_up_records'] as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'purok_id')
                && DB::table($table)->where('purok_id', $id)->exists()) {
                return ApiResponse::error(
                    'DUPLICATE',
                    'This Purok has linked health records and cannot be deleted. Set it inactive instead.',
                    409,
                );
            }
        }

        /** @var User $actor */
        $actor = auth()->guard('web')->user();
        DB::transaction(function () use ($id, $purok, $actor, $request): void {
            DB::table('puroks')->where('id', $id)->delete();
            $this->auditLogger->write(
                $actor,
                'delete',
                'puroks',
                $id,
                $this->basicValues($purok),
                null,
                $request,
            );
        });

        return ApiResponse::success(['deleted' => true]);
    }

    private function normalizeInput(array $input): array
    {
        $normalized = [];
        foreach ([
            'purok_key' => ['purok_key', 'purokKey'],
            'name' => ['name'],
            'households' => ['households'],
            'status' => ['status'],
        ] as $field => $aliases) {
            foreach ($aliases as $alias) {
                if (array_key_exists($alias, $input)) {
                    $normalized[$field] = $input[$alias];
                    break;
                }
            }
        }

        return $normalized;
    }

    private function present(object $purok): array
    {
        $bhws = DB::table('bhw_puroks as bp')
            ->join('users as u', 'u.id', '=', 'bp.bhw_id')
            ->where('bp.purok_id', $purok->id)
            ->whereNull('u.deleted_at')
            ->where('u.status', 'active')
            ->orderBy('u.last_name')
            ->get(['u.first_name', 'u.middle_initial', 'u.last_name']);

        return [
            'id' => (int) $purok->id,
            'purok_key' => $purok->purok_key,
            'name' => $purok->name,
            'households' => (int) $purok->households,
            'status' => $purok->status,
            'created_at' => $purok->created_at,
            'updated_at' => $purok->updated_at,
            'bhw_count' => $bhws->count(),
            'bhw_names' => $bhws->map(static fn (object $bhw): string => trim(
                $bhw->first_name.' '.($bhw->middle_initial ? $bhw->middle_initial.'. ' : '').$bhw->last_name,
            ))->implode(' & '),
        ];
    }

    private function basicValues(object $purok): array
    {
        return [
            'purok_key' => $purok->purok_key,
            'name' => $purok->name,
            'households' => (int) $purok->households,
            'status' => $purok->status,
        ];
    }
}

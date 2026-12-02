<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\ApiResponse;
use App\Support\AuditLogger;
use App\Support\HealthRecordSupport;
use App\Support\PurokAccess;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class ReferralController extends Controller
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly HealthRecordSupport $records,
        private readonly PurokAccess $purokAccess,
    ) {}

    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = auth()->guard('web')->user();
        $query = $this->baseQuery()->whereNull('r.deleted_at');
        if ($user->role === 'receiving') {
            $query->where('r.facility', $user->receiving_facility ?: '__no_assigned_facility__');
        } else {
            $query->whereIn('r.purok_id', $this->purokAccess->idsFor($user));
        }
        if ($request->query->has('purok_id')) {
            $purokId = filter_var($request->query('purok_id'), FILTER_VALIDATE_INT);
            if (
                ! $purokId
                || ($user->role !== 'receiving' && ! $this->purokAccess->contains($user, (int) $purokId))
            ) {
                return ApiResponse::error('FORBIDDEN', 'You do not have access to this Purok.', 403);
            }
            $query->where('r.purok_id', $purokId);
        }
        if ($request->filled('status')) {
            $query->where('r.referral_status', $request->query('status'));
        }
        if ($request->filled('q')) {
            $search = '%'.$request->query('q').'%';
            $query->where(function ($subquery) use ($search): void {
                $subquery->where('p.full_name', 'like', $search)
                    ->orWhere('r.referral_code', 'like', $search);
            });
        }
        [$page, $perPage, $offset] = $this->records->pagination($request->query());
        $total = (clone $query)->count('r.id');
        $rows = $query->orderByDesc('r.refer_date')->orderByDesc('r.id')
            ->offset($offset)->limit($perPage)->get();

        return ApiResponse::success($rows->map(static fn (object $row): array => (array) $row)->all(), [
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = auth()->guard('web')->user();
        if ($user->role === 'receiving') {
            return ApiResponse::error('FORBIDDEN', 'Receiving-facility users cannot create referrals.', 403);
        }
        $purokId = $this->records->resolvePurokId($request->all(), $user);
        if ($purokId instanceof JsonResponse) {
            return $purokId;
        }
        $validator = Validator::make($request->all(), [
            'name' => ['required_without_all:full_name,animal_bite_id,bite_id', 'string', 'max:191'],
            'full_name' => ['required_without_all:name,animal_bite_id,bite_id', 'string', 'max:191'],
            'sex' => ['sometimes', 'in:Male,Female,Unknown'],
            'birth_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'birthDate' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'refer_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'referDate' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'referral_status' => ['sometimes', 'in:Created,Pending'],
            'referralStatus' => ['sometimes', 'in:Created,Pending'],
            'patient_type' => ['sometimes', 'nullable', 'string', 'max:40'],
            'patientType' => ['sometimes', 'nullable', 'string', 'max:40'],
            'facility' => ['sometimes', 'nullable', 'string', 'max:255'],
            'referredTo' => ['sometimes', 'nullable', 'string', 'max:255'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:255'],
            'notes' => ['sometimes', 'nullable', 'string'],
            'animal_bite_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'bite_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'referral_code' => ['sometimes', 'string', 'max:32'],
            'code' => ['sometimes', 'string', 'max:32'],
            'received_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'completed_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'referred_by_user_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'referredBy' => ['sometimes', 'nullable', 'string', 'max:255'],
            'referred_by' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);
        if ($validator->fails()) {
            return ApiResponse::validation($validator->errors()->messages());
        }

        try {
            $id = DB::transaction(function () use ($request, $purokId, $user): int|JsonResponse {
                $code = $request->input('referral_code', $request->input('code'));
                $code = $code ?: 'RFL-'.now()->format('Y').'-'.strtoupper(bin2hex(random_bytes(5)));
                if (DB::table('referrals')->where('referral_code', $code)->exists()) {
                    return ApiResponse::error('DUPLICATE', 'A referral with this code already exists.', 409);
                }

                $biteId = (int) ($request->input('animal_bite_id') ?? $request->input('bite_id') ?? 0);
                $patientId = 0;
                if ($biteId > 0) {
                    $bite = DB::table('animal_bite_cases')
                        ->where('id', $biteId)
                        ->whereNull('deleted_at')
                        ->first();
                    if (! $bite || (int) $bite->purok_id !== $purokId) {
                        return ApiResponse::validation([
                            'animal_bite_id' => ['The selected animal-bite case is invalid for this referral.'],
                        ]);
                    }
                    $patientId = (int) $bite->patient_id;
                } else {
                    $patientId = $this->records->createPatient($request->all(), $purokId, 'Referral');
                    if ($patientId instanceof JsonResponse) {
                        return $patientId;
                    }
                    $biteId = (int) (DB::table('animal_bite_cases')
                        ->where('patient_id', $patientId)
                        ->where('purok_id', $purokId)
                        ->whereNull('deleted_at')
                        ->orderByDesc('id')
                        ->value('id') ?? 0);
                }

                $status = $request->input('referral_status', $request->input('referralStatus', 'Created'));
                $now = now();
                $id = (int) DB::table('referrals')->insertGetId([
                    'patient_id' => $patientId,
                    'purok_id' => $purokId,
                    'animal_bite_id' => $biteId > 0 ? $biteId : null,
                    'referral_code' => $code,
                    'qr_token' => bin2hex(random_bytes(32)),
                    'patient_type' => $request->input('patient_type', $request->input('patientType')),
                    'refer_date' => $request->input('refer_date', $request->input('referDate')),
                    'facility' => $request->input('facility', $request->input('referredTo')),
                    'reason' => $request->input('reason'),
                    'referral_status' => $status,
                    'received_date' => $request->input('received_date'),
                    'completed_date' => $request->input('completed_date'),
                    'notes' => $request->input('notes'),
                    'referred_by_user_id' => $this->resolveReferrer($request->all()),
                    'created_by' => $user->id,
                    'updated_by' => $user->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $this->auditLogger->write(
                    $user,
                    'create',
                    'referrals',
                    $id,
                    null,
                    $request->all(),
                    $request,
                );

                return $id;
            });
        } catch (UniqueConstraintViolationException) {
            return ApiResponse::error('DUPLICATE', 'A referral with this code already exists.', 409);
        }
        if ($id instanceof JsonResponse) {
            return $id;
        }

        return ApiResponse::success($this->findPresented($id))->setStatusCode(201);
    }

    public function show(int $id): JsonResponse
    {
        $referral = $this->findRecord($id);
        if (! $referral) {
            return ApiResponse::error('NOT_FOUND', 'Referral not found.', 404);
        }
        $access = $this->assertAccess($referral);
        if ($access !== null) {
            return $access;
        }

        return ApiResponse::success((array) $referral);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $referral = $this->findRecord($id);
        if (! $referral) {
            return ApiResponse::error('NOT_FOUND', 'Referral not found.', 404);
        }
        $access = $this->assertAccess($referral);
        if ($access !== null) {
            return $access;
        }
        /** @var User $user */
        $user = auth()->guard('web')->user();
        if ($user->role === 'receiving') {
            return ApiResponse::error('FORBIDDEN', 'Receiving-facility users cannot edit referrals.', 403);
        }
        $validator = Validator::make($request->all(), [
            'name' => ['sometimes', 'required', 'string', 'max:191'],
            'full_name' => ['sometimes', 'required', 'string', 'max:191'],
            'sex' => ['sometimes', 'in:Male,Female,Unknown'],
            'birth_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'birthDate' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'refer_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'referDate' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'referral_status' => ['sometimes', 'in:Created,Pending'],
            'referralStatus' => ['sometimes', 'in:Created,Pending'],
            'patient_type' => ['sometimes', 'nullable', 'string', 'max:40'],
            'patientType' => ['sometimes', 'nullable', 'string', 'max:40'],
            'facility' => ['sometimes', 'nullable', 'string', 'max:255'],
            'referredTo' => ['sometimes', 'nullable', 'string', 'max:255'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:255'],
            'notes' => ['sometimes', 'nullable', 'string'],
            'received_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'completed_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'referred_by_user_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'referredBy' => ['sometimes', 'nullable', 'string', 'max:255'],
            'referred_by' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);
        if ($validator->fails()) {
            return ApiResponse::validation($validator->errors()->messages());
        }

        $data = $validator->validated();
        $purokId = null;
        if ($request->exists('purok_id') || $request->exists('purok_key') || $request->exists('purokKey')) {
            $purokId = $this->records->resolvePurokId($request->all(), $user);
            if ($purokId instanceof JsonResponse) {
                return $purokId;
            }
            if (
                $referral->animal_bite_id !== null
                && (int) DB::table('animal_bite_cases')->where('id', $referral->animal_bite_id)->value('purok_id') !== $purokId
            ) {
                return ApiResponse::validation([
                    'purok_id' => ['The referral Purok must match its linked animal-bite case.'],
                ]);
            }
        }

        $changes = [];
        foreach ([
            'patient_type' => ['patient_type', 'patientType'],
            'refer_date' => ['refer_date', 'referDate'],
            'facility' => ['facility', 'referredTo'],
            'reason' => ['reason'],
            'notes' => ['notes'],
            'referral_status' => ['referral_status', 'referralStatus'],
            'received_date' => ['received_date'],
            'completed_date' => ['completed_date'],
        ] as $column => $aliases) {
            foreach ($aliases as $alias) {
                if (array_key_exists($alias, $data)) {
                    $changes[$column] = $data[$alias];
                    break;
                }
            }
        }
        if ($purokId !== null) {
            $changes['purok_id'] = $purokId;
        }
        if (array_intersect(['referred_by_user_id', 'referredBy', 'referred_by'], array_keys($data)) !== []) {
            $changes['referred_by_user_id'] = $this->resolveReferrer($data);
        }

        return DB::transaction(function () use ($request, $referral, $purokId, $changes, $user, $id): JsonResponse {
            $patientError = $this->records->updatePatient((int) $referral->patient_id, $request->all(), $purokId);
            if ($patientError !== null) {
                return $patientError;
            }
            if ($changes !== []) {
                $changes['updated_by'] = $user->id;
                $changes['updated_at'] = now();
                DB::table('referrals')->where('id', $id)->update($changes);
            }
            $this->auditLogger->write($user, 'update', 'referrals', $id, (array) $referral, $request->all(), $request);

            return ApiResponse::success($this->findPresented($id));
        });
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $referral = $this->findRecord($id);
        if (! $referral) {
            return ApiResponse::error('NOT_FOUND', 'Referral not found.', 404);
        }
        $access = $this->assertAccess($referral);
        if ($access !== null) {
            return $access;
        }
        /** @var User $user */
        $user = auth()->guard('web')->user();
        if ($user->role === 'receiving') {
            return ApiResponse::error('FORBIDDEN', 'Receiving-facility users cannot delete referrals.', 403);
        }

        DB::table('referrals')->where('id', $id)->update([
            'deleted_at' => now(),
            'updated_by' => $user->id,
            'updated_at' => now(),
        ]);
        $this->auditLogger->write($user, 'delete', 'referrals', $id, (array) $referral, null, $request);

        return ApiResponse::success(['deleted' => true]);
    }

    private function baseQuery(): Builder
    {
        return DB::table('referrals as r')
            ->join('patients as p', 'p.id', '=', 'r.patient_id')
            ->join('puroks as pk', 'pk.id', '=', 'r.purok_id')
            ->leftJoin('users as u', 'u.id', '=', 'r.referred_by_user_id')
            ->select([
                'r.*',
                'p.patient_code',
                'p.full_name',
                'p.sex',
                'p.address',
                'p.contact',
                'pk.purok_key',
                'pk.name as purok_name',
                'u.first_name as ref_first',
                'u.middle_initial as ref_mi',
                'u.last_name as ref_last',
            ]);
    }

    private function findRecord(int $id): ?object
    {
        $record = $this->baseQuery()->where('r.id', $id)->whereNull('r.deleted_at')->first();
        if (! $record) {
            return null;
        }
        $record->referred_by_name = $record->ref_first
            ? trim($record->ref_first.' '.($record->ref_mi ? $record->ref_mi.'. ' : '').$record->ref_last)
            : null;
        unset($record->ref_first, $record->ref_mi, $record->ref_last);

        return $record;
    }

    private function findPresented(int $id): array
    {
        return (array) $this->findRecord($id);
    }

    private function assertAccess(object $referral): ?JsonResponse
    {
        /** @var User $user */
        $user = auth()->guard('web')->user();
        if ($user->role === 'receiving') {
            if (! $user->receiving_facility || $user->receiving_facility !== $referral->facility) {
                return ApiResponse::error('FORBIDDEN', 'You do not have access to this referral.', 403);
            }

            return null;
        }
        if (! $this->purokAccess->contains($user, (int) $referral->purok_id)) {
            return ApiResponse::error('FORBIDDEN', 'You do not have access to this referral.', 403);
        }

        return null;
    }

    private function resolveReferrer(array $data): ?int
    {
        $id = (int) ($data['referred_by_user_id'] ?? 0);
        if ($id > 0) {
            return DB::table('users')->where('id', $id)->whereNull('deleted_at')->exists() ? $id : null;
        }
        $name = trim((string) ($data['referredBy'] ?? $data['referred_by'] ?? ''));
        if ($name === '') {
            return null;
        }
        foreach (DB::table('users')->whereNull('deleted_at')->get(['id', 'first_name', 'middle_initial', 'last_name']) as $row) {
            $fullName = trim($row->first_name.' '.($row->middle_initial ? $row->middle_initial.'. ' : '').$row->last_name);
            if ($fullName === $name) {
                return (int) $row->id;
            }
        }

        return null;
    }
}

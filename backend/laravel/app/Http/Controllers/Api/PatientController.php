<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\ApiResponse;
use App\Support\AuditLogger;
use App\Support\HealthRecordSupport;
use App\Support\PurokAccess;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class PatientController extends Controller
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
        $query = DB::table('patients as p')
            ->leftJoin('puroks as pk', 'pk.id', '=', 'p.purok_id')
            ->whereNull('p.deleted_at')
            ->whereIn('p.purok_id', $this->purokAccess->idsFor($user));

        if ($request->query->has('purok_id')) {
            $purokId = filter_var($request->query('purok_id'), FILTER_VALIDATE_INT);
            if (! $purokId || ! $this->purokAccess->contains($user, (int) $purokId)) {
                return ApiResponse::error('FORBIDDEN', 'You do not have access to this Purok.', 403);
            }
            $query->where('p.purok_id', $purokId);
        }
        if ($request->filled('type')) {
            $query->where('p.patient_type', $request->query('type'));
        }
        if ($request->filled('q')) {
            $search = '%'.$request->query('q').'%';
            $query->where(function ($subquery) use ($search): void {
                $subquery->where('p.full_name', 'like', $search)
                    ->orWhere('p.patient_code', 'like', $search);
            });
        }

        [$page, $perPage, $offset] = $this->records->pagination($request->query());
        $total = (clone $query)->count('p.id');
        $rows = $query->orderBy('p.full_name')
            ->offset($offset)
            ->limit($perPage)
            ->get([
                'p.*',
                'pk.purok_key',
                'pk.name as purok_name',
            ]);

        return ApiResponse::success($rows->map(fn (object $row): array => (array) $row)->all(), [
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = auth()->guard('web')->user();
        $typeValidator = Validator::make($request->all(), [
            'type' => ['sometimes', 'in:Child,Mother,AnimalBite,Referral,General'],
            'patient_type' => ['sometimes', 'in:Child,Mother,AnimalBite,Referral,General'],
        ]);
        if ($typeValidator->fails()) {
            return ApiResponse::validation($typeValidator->errors()->messages());
        }
        $purokId = $this->records->resolvePurokId($request->all(), $user);
        if ($purokId instanceof JsonResponse) {
            return $purokId;
        }

        try {
            $id = DB::transaction(function () use ($request, $purokId, $user): int|JsonResponse {
                $patientId = $this->records->createPatient(
                    $request->all(),
                    $purokId,
                    (string) ($request->input('type') ?? $request->input('patient_type') ?? 'General'),
                );
                if ($patientId instanceof JsonResponse) {
                    return $patientId;
                }

                $this->auditLogger->write(
                    $user,
                    'create',
                    'patients',
                    $patientId,
                    null,
                    $request->all(),
                    $request,
                );

                return $patientId;
            });
        } catch (UniqueConstraintViolationException) {
            return ApiResponse::error('DUPLICATE', 'A patient with this code already exists.', 409);
        }
        if ($id instanceof JsonResponse) {
            return $id;
        }

        return ApiResponse::success($this->findPresented($id))->setStatusCode(201);
    }

    public function show(int $id): JsonResponse
    {
        $patient = $this->findRecord($id);
        if (! $patient) {
            return ApiResponse::error('NOT_FOUND', 'Patient not found.', 404);
        }
        $access = $this->assertScope($patient);
        if ($access !== null) {
            return $access;
        }

        return ApiResponse::success((array) $patient);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $patient = $this->findRecord($id);
        if (! $patient) {
            return ApiResponse::error('NOT_FOUND', 'Patient not found.', 404);
        }
        $access = $this->assertScope($patient);
        if ($access !== null) {
            return $access;
        }

        /** @var User $user */
        $user = auth()->guard('web')->user();
        $purokId = null;
        if ($request->exists('purok_id') || $request->exists('purok_key') || $request->exists('purokKey')) {
            $purokId = $this->records->resolvePurokId($request->all(), $user);
            if ($purokId instanceof JsonResponse) {
                return $purokId;
            }
        }

        $error = $this->records->updatePatient($id, $request->all(), $purokId);
        if ($error !== null) {
            return $error;
        }
        $updated = $this->findRecord($id);
        $this->auditLogger->write($user, 'update', 'patients', $id, (array) $patient, $request->all(), $request);

        return ApiResponse::success((array) $updated);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $patient = $this->findRecord($id);
        if (! $patient) {
            return ApiResponse::error('NOT_FOUND', 'Patient not found.', 404);
        }
        $access = $this->assertScope($patient);
        if ($access !== null) {
            return $access;
        }

        foreach (['children', 'maternal_records', 'bp_records', 'animal_bite_cases', 'referrals'] as $table) {
            if (DB::table($table)->where('patient_id', $id)->exists()) {
                return ApiResponse::error(
                    'CONFLICT',
                    'This patient has linked health records and cannot be deleted.',
                    409,
                );
            }
        }

        /** @var User $user */
        $user = auth()->guard('web')->user();
        DB::table('patients')->where('id', $id)->update([
            'deleted_at' => now(),
            'updated_at' => now(),
        ]);
        $this->auditLogger->write($user, 'delete', 'patients', $id, (array) $patient, null, $request);

        return ApiResponse::success(['deleted' => true]);
    }

    private function findRecord(int $id): ?object
    {
        return DB::table('patients as p')
            ->leftJoin('puroks as pk', 'pk.id', '=', 'p.purok_id')
            ->where('p.id', $id)
            ->whereNull('p.deleted_at')
            ->first(['p.*', 'pk.purok_key', 'pk.name as purok_name']);
    }

    private function findPresented(int $id): array
    {
        return (array) $this->findRecord($id);
    }

    private function assertScope(object $patient): ?JsonResponse
    {
        /** @var User $user */
        $user = auth()->guard('web')->user();
        if (
            $user->role !== 'admin'
            && ($patient->purok_id === null || ! $this->purokAccess->contains($user, (int) $patient->purok_id))
        ) {
            return ApiResponse::error('FORBIDDEN', 'You do not have access to this patient.', 403);
        }

        return null;
    }
}

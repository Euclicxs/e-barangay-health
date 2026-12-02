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

class MaternalController extends Controller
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
        $query = $this->baseQuery()
            ->whereNull('m.deleted_at')
            ->whereIn('m.purok_id', $this->purokAccess->idsFor($user));
        if ($request->query->has('purok_id')) {
            $purokId = filter_var($request->query('purok_id'), FILTER_VALIDATE_INT);
            if (! $purokId || ! $this->purokAccess->contains($user, (int) $purokId)) {
                return ApiResponse::error('FORBIDDEN', 'You do not have access to this Purok.', 403);
            }
            $query->where('m.purok_id', $purokId);
        }
        if ($request->filled('q')) {
            $search = '%'.$request->query('q').'%';
            $query->where(function ($subquery) use ($search): void {
                $subquery->where('p.full_name', 'like', $search)
                    ->orWhere('m.maternal_code', 'like', $search);
            });
        }

        [$page, $perPage, $offset] = $this->records->pagination($request->query());
        $total = (clone $query)->count('m.id');
        $rows = $query->orderBy('p.full_name')->offset($offset)->limit($perPage)->get();

        return ApiResponse::success(
            $rows->map(fn (object $row): array => $this->decorate($row))->all(),
            ['page' => $page, 'per_page' => $perPage, 'total' => $total],
        );
    }

    public function store(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = auth()->guard('web')->user();
        $purokId = $this->records->resolvePurokId($request->all(), $user);
        if ($purokId instanceof JsonResponse) {
            return $purokId;
        }
        $validation = $this->validateMaternal($request->all(), true);
        if ($validation !== null) {
            return $validation;
        }

        try {
            $id = DB::transaction(function () use ($request, $purokId, $user): int|JsonResponse {
                $patientId = $this->records->createPatient($request->all(), $purokId, 'Mother');
                if ($patientId instanceof JsonResponse) {
                    return $patientId;
                }
                $patientCode = DB::table('patients')->where('id', $patientId)->value('patient_code');
                $code = $request->input('maternal_code', $request->input('code', $patientCode));
                $now = now();
                $id = (int) DB::table('maternal_records')->insertGetId([
                    'patient_id' => $patientId,
                    'maternal_code' => $code,
                    'purok_id' => $purokId,
                    'last_visit_date' => $request->input('last_visit_date', $request->input('lastVisitDate')),
                    'next_visit_date' => $request->input('next_visit_date', $request->input('nextVisitDate')),
                    'weight_kg' => $request->input('weight_kg', $request->input('weight')),
                    'status' => $request->input('status'),
                    'created_by' => $user->id,
                    'updated_by' => $user->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                if ($this->hasVisitPayload($request->all())) {
                    $this->insertVisit($id, $patientId, $request->all(), $user);
                }
                $this->auditLogger->write(
                    $user,
                    'create',
                    'maternal_records',
                    $id,
                    null,
                    $request->all(),
                    $request,
                );

                return $id;
            });
        } catch (UniqueConstraintViolationException) {
            return ApiResponse::error('DUPLICATE', 'A maternal record with this code already exists.', 409);
        }
        if ($id instanceof JsonResponse) {
            return $id;
        }

        return ApiResponse::success($this->findPresented($id))->setStatusCode(201);
    }

    public function show(int $id): JsonResponse
    {
        $record = $this->findRecord($id);
        if (! $record) {
            return ApiResponse::error('NOT_FOUND', 'Maternal record not found.', 404);
        }
        $access = $this->assertScope($record);
        if ($access !== null) {
            return $access;
        }

        return ApiResponse::success($this->decorate($record));
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $record = $this->findRecord($id);
        if (! $record) {
            return ApiResponse::error('NOT_FOUND', 'Maternal record not found.', 404);
        }
        $access = $this->assertScope($record);
        if ($access !== null) {
            return $access;
        }
        $validation = $this->validateMaternal($request->all(), false);
        if ($validation !== null) {
            return $validation;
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

        try {
            DB::transaction(function () use ($request, $record, $id, $purokId, $user): void {
                $patientError = $this->records->updatePatient((int) $record->patient_id, $request->all(), $purokId);
                if ($patientError !== null) {
                    throw new \LogicException('Patient validation changed after request validation.');
                }
                $changes = [];
                foreach ([
                    'last_visit_date' => ['last_visit_date', 'lastVisitDate'],
                    'next_visit_date' => ['next_visit_date', 'nextVisitDate'],
                    'weight_kg' => ['weight_kg', 'weight'],
                    'status' => ['status'],
                ] as $column => $aliases) {
                    foreach ($aliases as $alias) {
                        if ($request->exists($alias)) {
                            $changes[$column] = $request->input($alias) ?: null;
                            break;
                        }
                    }
                }
                if ($purokId !== null) {
                    $changes['purok_id'] = $purokId;
                }
                if ($changes !== []) {
                    $changes['updated_by'] = $user->id;
                    $changes['updated_at'] = now();
                    DB::table('maternal_records')->where('id', $id)->update($changes);
                }
                if ($this->hasVisitPayload($request->all())) {
                    $visitId = (int) $request->input('visit_id', 0);
                    if ($visitId <= 0) {
                        $visitId = (int) (DB::table('prenatal_visits')
                            ->where('maternal_record_id', $id)
                            ->orderByDesc('visit_date')
                            ->orderByDesc('id')
                            ->value('id') ?? 0);
                    }
                    if ($visitId > 0) {
                        $this->updateVisitRecord($visitId, $id, (int) $record->patient_id, $request->all(), $user);
                    } else {
                        $this->insertVisit($id, (int) $record->patient_id, $request->all(), $user);
                    }
                }
                $this->auditLogger->write($user, 'update', 'maternal_records', $id, (array) $record, $request->all(), $request);
            });
        } catch (UniqueConstraintViolationException) {
            return ApiResponse::error('DUPLICATE', 'A maternal record with this code already exists.', 409);
        }

        return ApiResponse::success($this->findPresented($id));
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $record = $this->findRecord($id);
        if (! $record) {
            return ApiResponse::error('NOT_FOUND', 'Maternal record not found.', 404);
        }
        $access = $this->assertScope($record);
        if ($access !== null) {
            return $access;
        }

        /** @var User $user */
        $user = auth()->guard('web')->user();
        DB::table('maternal_records')->where('id', $id)->update([
            'deleted_at' => now(),
            'updated_by' => $user->id,
            'updated_at' => now(),
        ]);
        $this->auditLogger->write($user, 'delete', 'maternal_records', $id, (array) $record, null, $request);

        return ApiResponse::success(['deleted' => true]);
    }

    public function visits(int $id): JsonResponse
    {
        $record = $this->findRecord($id);
        if (! $record) {
            return ApiResponse::error('NOT_FOUND', 'Maternal record not found.', 404);
        }
        $access = $this->assertScope($record);
        if ($access !== null) {
            return $access;
        }

        return ApiResponse::success(DB::table('prenatal_visits')
            ->where('maternal_record_id', $id)
            ->orderByDesc('visit_date')
            ->orderByDesc('id')
            ->get()
            ->map(static fn (object $visit): array => (array) $visit)
            ->all());
    }

    public function addVisit(Request $request, int $id): JsonResponse
    {
        $record = $this->findRecord($id);
        if (! $record) {
            return ApiResponse::error('NOT_FOUND', 'Maternal record not found.', 404);
        }
        $access = $this->assertScope($record);
        if ($access !== null) {
            return $access;
        }
        $validation = $this->validateMaternal($request->all(), false);
        if ($validation !== null) {
            return $validation;
        }

        /** @var User $user */
        $user = auth()->guard('web')->user();
        $visitId = DB::transaction(function () use ($request, $id, $record, $user): int {
            $visitId = $this->insertVisit($id, (int) $record->patient_id, $request->all(), $user);
            $this->auditLogger->write($user, 'create', 'prenatal_visits', $visitId, null, $request->all(), $request);

            return $visitId;
        });

        return ApiResponse::success($this->findPresented($id), ['visit_id' => $visitId])->setStatusCode(201);
    }

    public function updateVisit(Request $request, int $visitId): JsonResponse
    {
        $visit = DB::table('prenatal_visits as pv')
            ->join('maternal_records as m', 'm.id', '=', 'pv.maternal_record_id')
            ->where('pv.id', $visitId)
            ->whereNull('m.deleted_at')
            ->first(['pv.*', 'm.purok_id', 'm.patient_id']);
        if (! $visit) {
            return ApiResponse::error('NOT_FOUND', 'Prenatal visit not found.', 404);
        }
        $access = $this->assertPurok((int) $visit->purok_id);
        if ($access !== null) {
            return $access;
        }
        $validation = $this->validateMaternal($request->all(), false);
        if ($validation !== null) {
            return $validation;
        }
        /** @var User $user */
        $user = auth()->guard('web')->user();
        DB::transaction(function () use ($request, $visit, $visitId, $user): void {
            $this->updateVisitRecord($visitId, (int) $visit->maternal_record_id, (int) $visit->patient_id, $request->all(), $user);
            $this->auditLogger->write($user, 'update', 'prenatal_visits', $visitId, (array) $visit, $request->all(), $request);
        });

        return ApiResponse::success(['updated' => true]);
    }

    public function deleteVisit(Request $request, int $visitId): JsonResponse
    {
        $visit = DB::table('prenatal_visits as pv')
            ->join('maternal_records as m', 'm.id', '=', 'pv.maternal_record_id')
            ->where('pv.id', $visitId)
            ->whereNull('m.deleted_at')
            ->first(['pv.*', 'm.purok_id']);
        if (! $visit) {
            return ApiResponse::error('NOT_FOUND', 'Prenatal visit not found.', 404);
        }
        $access = $this->assertPurok((int) $visit->purok_id);
        if ($access !== null) {
            return $access;
        }

        DB::table('prenatal_visits')->where('id', $visitId)->delete();
        /** @var User $user */
        $user = auth()->guard('web')->user();
        $this->auditLogger->write($user, 'delete', 'prenatal_visits', $visitId, (array) $visit, null, $request);

        return ApiResponse::success(['deleted' => true]);
    }

    private function baseQuery(): Builder
    {
        return DB::table('maternal_records as m')
            ->join('patients as p', 'p.id', '=', 'm.patient_id')
            ->join('puroks as pk', 'pk.id', '=', 'm.purok_id')
            ->select(['m.*', 'p.patient_code', 'p.full_name', 'p.birth_date', 'p.address', 'p.contact', 'pk.purok_key', 'pk.name as purok_name']);
    }

    private function findRecord(int $id): ?object
    {
        return $this->baseQuery()->where('m.id', $id)->whereNull('m.deleted_at')->first();
    }

    private function findPresented(int $id): array
    {
        $record = $this->findRecord($id);

        return $record ? $this->decorate($record) : [];
    }

    private function decorate(object $record): array
    {
        $row = (array) $record;
        $visits = DB::table('prenatal_visits')
            ->where('maternal_record_id', $record->id)
            ->orderByDesc('visit_date')
            ->orderByDesc('id')
            ->get()
            ->map(static fn (object $visit): array => (array) $visit)
            ->all();
        $latest = $visits[0] ?? null;
        $today = now()->toDateString();
        if (in_array((string) $record->status, ['completed', 'Completed', 'complete', 'Complete'], true)) {
            $row['follow_up_status'] = 'completed';
        } elseif ($record->next_visit_date !== null && $record->next_visit_date < $today) {
            $row['follow_up_status'] = 'overdue';
        } elseif ($record->next_visit_date === $today) {
            $row['follow_up_status'] = 'due';
        } else {
            $row['follow_up_status'] = 'scheduled';
        }
        $row['visits'] = $visits;
        $row['latest_visit'] = $latest;
        $row['bp_systolic'] = $latest['bp_systolic'] ?? null;
        $row['bp_diastolic'] = $latest['bp_diastolic'] ?? null;
        $row['blood_pressure'] = $latest && $latest['bp_systolic'] !== null && $latest['bp_diastolic'] !== null
            ? $latest['bp_systolic'].'/'.$latest['bp_diastolic']
            : null;
        $row['pulse_rate'] = $latest['pulse_rate'] ?? null;
        $row['temperature_c'] = $latest['temperature_c'] ?? null;
        $row['tt_dose'] = $latest['tt_dose'] ?? null;
        $row['iron'] = (int) ($latest['iron'] ?? 0);

        return $row;
    }

    private function assertScope(object $record): ?JsonResponse
    {
        return $this->assertPurok((int) $record->purok_id);
    }

    private function assertPurok(int $purokId): ?JsonResponse
    {
        /** @var User $user */
        $user = auth()->guard('web')->user();
        if (! $this->purokAccess->contains($user, $purokId)) {
            return ApiResponse::error('FORBIDDEN', 'You do not have access to this health record.', 403);
        }

        return null;
    }

    private function validateMaternal(array $data, bool $creating): ?JsonResponse
    {
        $rules = [
            'birth_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'birthDate' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'last_visit_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'lastVisitDate' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'next_visit_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'nextVisitDate' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'visit_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'weight_kg' => ['sometimes', 'nullable', 'numeric', 'between:20,300'],
            'weight' => ['sometimes', 'nullable', 'numeric', 'between:20,300'],
            'pulse_rate' => ['sometimes', 'nullable', 'numeric', 'between:30,220'],
            'pr' => ['sometimes', 'nullable', 'numeric', 'between:30,220'],
            'temperature_c' => ['sometimes', 'nullable', 'numeric', 'between:25,45'],
            'temp' => ['sometimes', 'nullable', 'numeric', 'between:25,45'],
            'bp_systolic' => ['sometimes', 'nullable', 'integer', 'between:40,300'],
            'systolic' => ['sometimes', 'nullable', 'integer', 'between:40,300'],
            'bp_diastolic' => ['sometimes', 'nullable', 'integer', 'between:20,200'],
            'diastolic' => ['sometimes', 'nullable', 'integer', 'between:20,200'],
            'iron' => ['sometimes', 'boolean'],
            'name' => ['sometimes', 'required', 'string', 'max:191'],
            'full_name' => ['sometimes', 'required', 'string', 'max:191'],
            'sex' => ['sometimes', 'in:Male,Female,Unknown'],
        ];
        if ($creating) {
            $rules['name'] = ['required_without:full_name', 'string', 'max:191'];
            $rules['full_name'] = ['required_without:name', 'string', 'max:191'];
        }
        $validator = Validator::make($data, $rules);
        if ($validator->fails()) {
            return ApiResponse::validation($validator->errors()->messages());
        }
        [$systolic, $diastolic] = $this->bpParts($data);
        $hasBp = array_key_exists('bp', $data) || array_key_exists('blood_pressure', $data)
            || array_key_exists('bp_systolic', $data) || array_key_exists('systolic', $data)
            || array_key_exists('bp_diastolic', $data) || array_key_exists('diastolic', $data);
        if ($hasBp && (($systolic === null) !== ($diastolic === null))) {
            return ApiResponse::validation(['blood_pressure' => ['Systolic and diastolic readings must both be provided.']]);
        }
        if ($hasBp && $systolic === null && $diastolic === null && trim((string) ($data['bp'] ?? $data['blood_pressure'] ?? '')) !== '') {
            return ApiResponse::validation(['blood_pressure' => ['Blood pressure must be in systolic/diastolic format.']]);
        }

        return null;
    }

    private function hasVisitPayload(array $data): bool
    {
        return array_intersect([
            'bp', 'blood_pressure', 'bp_systolic', 'systolic', 'bp_diastolic', 'diastolic',
            'pr', 'pulse_rate', 'temp', 'temperature_c', 'ttDose', 'tt_dose', 'iron',
            'visit_date', 'lastVisitDate', 'notes',
        ], array_keys($data)) !== [];
    }

    private function bpParts(array $data): array
    {
        $systolic = $data['bp_systolic'] ?? $data['systolic'] ?? null;
        $diastolic = $data['bp_diastolic'] ?? $data['diastolic'] ?? null;
        $pressure = (string) ($data['bp'] ?? $data['blood_pressure'] ?? '');
        if (($systolic === null || $diastolic === null) && preg_match('#^\s*(\d{2,3})\s*/\s*(\d{2,3})\s*$#', $pressure, $matches)) {
            $systolic = (int) $matches[1];
            $diastolic = (int) $matches[2];
        }

        return [
            $systolic === null || $systolic === '' ? null : (int) $systolic,
            $diastolic === null || $diastolic === '' ? null : (int) $diastolic,
        ];
    }

    private function insertVisit(int $maternalId, int $patientId, array $data, User $user): int
    {
        [$systolic, $diastolic] = $this->bpParts($data);
        $date = $data['visit_date'] ?? $data['last_visit_date'] ?? $data['lastVisitDate'] ?? null;
        $pulse = $data['pulse_rate'] ?? $data['pr'] ?? null;
        $now = now();
        $visitId = (int) DB::table('prenatal_visits')->insertGetId([
            'maternal_record_id' => $maternalId,
            'visit_date' => $date,
            'weight_kg' => $data['weight_kg'] ?? $data['weight'] ?? null,
            'bp_systolic' => $systolic,
            'bp_diastolic' => $diastolic,
            'pulse_rate' => $pulse,
            'temperature_c' => $data['temperature_c'] ?? $data['temp'] ?? null,
            'tt_dose' => $this->ttDose($data['tt_dose'] ?? $data['ttDose'] ?? null),
            'iron' => $this->booleanValue($data['iron'] ?? false),
            'notes' => $data['notes'] ?? null,
            'created_by' => $user->id,
            'created_at' => $now,
        ]);
        if ($systolic !== null && $diastolic !== null) {
            DB::table('bp_records')->insert([
                'patient_id' => $patientId,
                'maternal_record_id' => $maternalId,
                'reading_date' => $date,
                'systolic' => $systolic,
                'diastolic' => $diastolic,
                'pulse' => $pulse,
                'measured_by' => $user->id,
                'created_at' => $now,
            ]);
        }

        return $visitId;
    }

    private function updateVisitRecord(int $visitId, int $maternalId, int $patientId, array $data, User $user): void
    {
        $visit = DB::table('prenatal_visits')->where('id', $visitId)->where('maternal_record_id', $maternalId)->first();
        if (! $visit) {
            return;
        }
        [$systolic, $diastolic] = $this->bpParts($data);
        $changes = [];
        foreach ([
            'visit_date' => ['visit_date', 'last_visit_date', 'lastVisitDate'],
            'weight_kg' => ['weight_kg', 'weight'],
            'pulse_rate' => ['pulse_rate', 'pr'],
            'temperature_c' => ['temperature_c', 'temp'],
            'notes' => ['notes'],
        ] as $column => $aliases) {
            foreach ($aliases as $alias) {
                if (array_key_exists($alias, $data)) {
                    $changes[$column] = $data[$alias];
                    break;
                }
            }
        }
        if (array_intersect(
            ['bp', 'blood_pressure', 'bp_systolic', 'systolic', 'bp_diastolic', 'diastolic'],
            array_keys($data),
        ) !== []) {
            $changes['bp_systolic'] = $systolic;
            $changes['bp_diastolic'] = $diastolic;
        }
        if (array_key_exists('tt_dose', $data) || array_key_exists('ttDose', $data)) {
            $changes['tt_dose'] = $this->ttDose($data['tt_dose'] ?? $data['ttDose']);
        }
        if (array_key_exists('iron', $data)) {
            $changes['iron'] = $this->booleanValue($data['iron']);
        }
        if ($changes !== []) {
            DB::table('prenatal_visits')->where('id', $visitId)->update($changes);
        }
        if ($systolic !== null && $diastolic !== null) {
            $bpId = DB::table('bp_records')->where('maternal_record_id', $maternalId)->orderByDesc('id')->value('id');
            $bpChanges = [
                'reading_date' => $data['visit_date'] ?? $data['last_visit_date'] ?? $data['lastVisitDate'] ?? $visit->visit_date,
                'systolic' => $systolic,
                'diastolic' => $diastolic,
                'pulse' => $data['pulse_rate'] ?? $data['pr'] ?? $visit->pulse_rate,
            ];
            if ($bpId) {
                DB::table('bp_records')->where('id', $bpId)->update($bpChanges);
            } else {
                DB::table('bp_records')->insert($bpChanges + [
                    'patient_id' => $patientId,
                    'maternal_record_id' => $maternalId,
                    'measured_by' => $user->id,
                    'created_at' => now(),
                ]);
            }
        }
    }

    private function ttDose(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return preg_match('/(\d+)/', (string) $value, $matches) ? (int) $matches[1] : null;
    }

    private function booleanValue(mixed $value): int
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
    }
}

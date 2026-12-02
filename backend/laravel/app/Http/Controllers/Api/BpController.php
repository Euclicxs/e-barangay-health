<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\ApiResponse;
use App\Support\AuditLogger;
use App\Support\HealthRecordSupport;
use App\Support\PurokAccess;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class BpController extends Controller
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
        $query = $this->baseQuery()->whereIn('p.purok_id', $this->purokAccess->idsFor($user));

        if ($request->query->has('purok_id')) {
            $purokId = filter_var($request->query('purok_id'), FILTER_VALIDATE_INT);
            if (! $purokId || ! $this->purokAccess->contains($user, (int) $purokId)) {
                return ApiResponse::error('FORBIDDEN', 'You do not have access to this Purok.', 403);
            }
            $query->where('p.purok_id', $purokId);
        }
        if ($request->filled('patient_id')) {
            $query->where('b.patient_id', (int) $request->query('patient_id'));
        }
        if ($request->filled('q')) {
            $search = '%'.$request->query('q').'%';
            $query->where(function ($subquery) use ($search): void {
                $subquery->where('p.full_name', 'like', $search)
                    ->orWhere('p.patient_code', 'like', $search);
            });
        }

        [$page, $perPage, $offset] = $this->records->pagination($request->query());
        $total = (clone $query)->count('b.id');
        $rows = $query->orderByDesc('b.reading_date')->orderByDesc('b.id')
            ->offset($offset)->limit($perPage)->get();

        return ApiResponse::success($rows->map(fn (object $row): array => $this->decorate($row))->all(), [
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'patient_id' => ['required', 'integer', 'min:1'],
            'systolic' => ['sometimes', 'nullable', 'integer', 'between:40,300'],
            'bp_systolic' => ['sometimes', 'nullable', 'integer', 'between:40,300'],
            'diastolic' => ['sometimes', 'nullable', 'integer', 'between:20,200'],
            'bp_diastolic' => ['sometimes', 'nullable', 'integer', 'between:20,200'],
            'reading_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'visit_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'bp' => ['sometimes', 'string', 'regex:/^\\s*\\d{2,3}\\s*\\/\\s*\\d{2,3}\\s*$/'],
            'blood_pressure' => ['sometimes', 'string', 'regex:/^\\s*\\d{2,3}\\s*\\/\\s*\\d{2,3}\\s*$/'],
            'maternal_record_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'pulse' => ['sometimes', 'nullable', 'integer', 'between:30,220'],
            'pr' => ['sometimes', 'nullable', 'integer', 'between:30,220'],
            'pulse_rate' => ['sometimes', 'nullable', 'integer', 'between:30,220'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);
        if ($validator->fails()) {
            return ApiResponse::validation($validator->errors()->messages());
        }

        $data = $validator->validated();
        [$systolic, $diastolic] = $this->bpParts($data);
        if ($systolic === null || $diastolic === null) {
            return ApiResponse::validation(['blood_pressure' => ['Systolic and diastolic readings are required.']]);
        }

        $patient = $this->records->patient((int) $data['patient_id']);
        if (! $patient) {
            return ApiResponse::validation(['patient_id' => ['Patient does not exist.']]);
        }
        if (! empty($data['maternal_record_id'])) {
            $maternalPatientId = DB::table('maternal_records')
                ->where('id', $data['maternal_record_id'])
                ->whereNull('deleted_at')
                ->value('patient_id');
            if ((int) $maternalPatientId !== (int) $patient->id) {
                return ApiResponse::validation(['maternal_record_id' => ['The maternal record does not belong to this patient.']]);
            }
        }
        $access = $this->assertScope((int) $patient->purok_id);
        if ($access !== null) {
            return $access;
        }

        /** @var User $user */
        $user = auth()->guard('web')->user();
        $id = (int) DB::table('bp_records')->insertGetId([
            'patient_id' => $patient->id,
            'maternal_record_id' => $data['maternal_record_id'] ?? null,
            'reading_date' => $data['reading_date'] ?? $data['date'] ?? $data['visit_date'] ?? null,
            'systolic' => $systolic,
            'diastolic' => $diastolic,
            'pulse' => $data['pulse'] ?? $data['pr'] ?? $data['pulse_rate'] ?? null,
            'notes' => $data['notes'] ?? null,
            'measured_by' => $user->id,
            'created_at' => now(),
        ]);
        $row = $this->findRecord($id);
        $this->auditLogger->write($user, 'create', 'bp_records', $id, null, $request->all(), $request);

        return ApiResponse::success($this->decorate($row))->setStatusCode(201);
    }

    public function show(int $id): JsonResponse
    {
        $row = $this->findRecord($id);
        if (! $row) {
            return ApiResponse::error('NOT_FOUND', 'BP record not found.', 404);
        }
        $access = $this->assertScope((int) $row->purok_id);
        if ($access !== null) {
            return $access;
        }

        return ApiResponse::success($this->decorate($row));
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $row = $this->findRecord($id);
        if (! $row) {
            return ApiResponse::error('NOT_FOUND', 'BP record not found.', 404);
        }
        $access = $this->assertScope((int) $row->purok_id);
        if ($access !== null) {
            return $access;
        }

        $validator = Validator::make($request->all(), [
            'systolic' => ['sometimes', 'integer', 'between:40,300'],
            'bp_systolic' => ['sometimes', 'integer', 'between:40,300'],
            'diastolic' => ['sometimes', 'integer', 'between:20,200'],
            'bp_diastolic' => ['sometimes', 'integer', 'between:20,200'],
            'bp' => ['sometimes', 'string', 'regex:/^\\s*\\d{2,3}\\s*\\/\\s*\\d{2,3}\\s*$/'],
            'blood_pressure' => ['sometimes', 'string', 'regex:/^\\s*\\d{2,3}\\s*\\/\\s*\\d{2,3}\\s*$/'],
            'reading_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'visit_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'pulse' => ['sometimes', 'nullable', 'integer', 'between:30,220'],
            'pr' => ['sometimes', 'nullable', 'integer', 'between:30,220'],
            'pulse_rate' => ['sometimes', 'nullable', 'integer', 'between:30,220'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);
        if ($validator->fails()) {
            return ApiResponse::validation($validator->errors()->messages());
        }

        $data = $validator->validated();
        $changes = [];
        foreach ([
            'reading_date' => ['reading_date', 'date', 'visit_date'],
            'pulse' => ['pulse', 'pr', 'pulse_rate'],
            'notes' => ['notes'],
        ] as $column => $aliases) {
            foreach ($aliases as $alias) {
                if (array_key_exists($alias, $data)) {
                    $changes[$column] = $data[$alias];
                    break;
                }
            }
        }
        if (array_intersect(['systolic', 'bp_systolic', 'diastolic', 'bp_diastolic', 'bp', 'blood_pressure'], array_keys($data)) !== []) {
            [$systolic, $diastolic] = $this->bpParts($data);
            if ($systolic === null || $diastolic === null) {
                return ApiResponse::validation(['blood_pressure' => ['Both systolic and diastolic values are required.']]);
            }
            $changes['systolic'] = $systolic;
            $changes['diastolic'] = $diastolic;
        }
        if ($changes !== []) {
            DB::table('bp_records')->where('id', $id)->update($changes);
        }
        /** @var User $user */
        $user = auth()->guard('web')->user();
        $this->auditLogger->write($user, 'update', 'bp_records', $id, (array) $row, $data, $request);

        return ApiResponse::success($this->decorate($this->findRecord($id)));
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $row = $this->findRecord($id);
        if (! $row) {
            return ApiResponse::error('NOT_FOUND', 'BP record not found.', 404);
        }
        $access = $this->assertScope((int) $row->purok_id);
        if ($access !== null) {
            return $access;
        }

        DB::table('bp_records')->where('id', $id)->delete();
        /** @var User $user */
        $user = auth()->guard('web')->user();
        $this->auditLogger->write($user, 'delete', 'bp_records', $id, (array) $row, null, $request);

        return ApiResponse::success(['deleted' => true]);
    }

    private function baseQuery(): Builder
    {
        return DB::table('bp_records as b')
            ->join('patients as p', 'p.id', '=', 'b.patient_id')
            ->leftJoin('puroks as pk', 'pk.id', '=', 'p.purok_id')
            ->select(['b.*', 'p.full_name', 'p.patient_code', 'p.purok_id', 'pk.purok_key', 'pk.name as purok_name']);
    }

    private function findRecord(int $id): ?object
    {
        return $this->baseQuery()->where('b.id', $id)->first();
    }

    private function decorate(object $row): array
    {
        $data = (array) $row;
        $systolic = (int) $row->systolic;
        $diastolic = (int) $row->diastolic;
        $data['monitoring_indicator'] = $systolic >= 140 || $diastolic >= 90
            ? 'requires monitoring'
            : 'no elevated range recorded';

        return $data;
    }

    private function assertScope(int $purokId): ?JsonResponse
    {
        /** @var User $user */
        $user = auth()->guard('web')->user();
        if (! $this->purokAccess->contains($user, $purokId)) {
            return ApiResponse::error('FORBIDDEN', 'You do not have access to this health record.', 403);
        }

        return null;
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
}

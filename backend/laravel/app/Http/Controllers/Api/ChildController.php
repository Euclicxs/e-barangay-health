<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\ApiResponse;
use App\Support\AuditLogger;
use App\Support\HealthRecordSupport;
use App\Support\PurokAccess;
use App\Support\VaccineInventoryException;
use App\Support\VaccineInventoryService;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class ChildController extends Controller
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly HealthRecordSupport $records,
        private readonly PurokAccess $purokAccess,
        private readonly VaccineInventoryService $vaccineInventory,
    ) {}

    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = auth()->guard('web')->user();
        $query = $this->baseQuery()
            ->whereNull('c.deleted_at')
            ->whereIn('c.purok_id', $this->purokAccess->idsFor($user));

        if ($request->query->has('purok_id')) {
            $purokId = filter_var($request->query('purok_id'), FILTER_VALIDATE_INT);
            if (! $purokId || ! $this->purokAccess->contains($user, (int) $purokId)) {
                return ApiResponse::error('FORBIDDEN', 'You do not have access to this Purok.', 403);
            }
            $query->where('c.purok_id', $purokId);
        }
        if ($request->filled('q')) {
            $search = '%'.$request->query('q').'%';
            $query->where(function ($subquery) use ($search): void {
                $subquery->where('p.full_name', 'like', $search)
                    ->orWhere('p.patient_code', 'like', $search);
            });
        }

        [$page, $perPage, $offset] = $this->records->pagination($request->query());
        $total = (clone $query)->count('c.id');
        $rows = $query->orderBy('p.full_name')->offset($offset)->limit($perPage)->get();
        $children = $rows->map(fn (object $row): array => $this->decorate($row))->all();

        return ApiResponse::success($children, ['page' => $page, 'per_page' => $perPage, 'total' => $total]);
    }

    public function store(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = auth()->guard('web')->user();
        $purokId = $this->records->resolvePurokId($request->all(), $user);
        if ($purokId instanceof JsonResponse) {
            return $purokId;
        }
        $validation = $this->validateChild($request->all(), true);
        if ($validation !== null) {
            return $validation;
        }
        $validation = $this->validateVaccines($request->input('vaccines', []));
        if ($validation !== null) {
            return $validation;
        }

        try {
            $childId = DB::transaction(function () use ($request, $purokId, $user): int|JsonResponse {
                $guardianId = $this->guardianId($request->all());
                if ($guardianId instanceof JsonResponse) {
                    return $guardianId;
                }
                $patientId = $this->records->createPatient($request->all(), $purokId, 'Child');
                if ($patientId instanceof JsonResponse) {
                    return $patientId;
                }
                $now = now();
                $childId = (int) DB::table('children')->insertGetId([
                    'patient_id' => $patientId,
                    'guardian_patient_id' => $guardianId,
                    'purok_id' => $purokId,
                    'birth_date' => $request->input('birth_date', $request->input('birthDate')),
                    'sex' => $request->input('sex', 'Unknown'),
                    'address' => $request->input('address'),
                    'contact' => $request->input('contact'),
                    'last_visit_date' => $request->input('last_visit_date', $request->input('lastVisitDate')),
                    'next_visit_date' => $request->input('next_visit_date', $request->input('nextVisitDate')),
                    'weight_kg' => $request->input('weight_kg', $request->input('weight')),
                    'height_cm' => $request->input('height_cm', $request->input('height')),
                    'temperature_c' => $request->input('temperature_c', $request->input('temp')),
                    'respiratory_rate' => $request->input('respiratory_rate', $request->input('rr')),
                    'muac_cm' => $request->input('muac_cm', $request->input('muac')),
                    'created_by' => $user->id,
                    'updated_by' => $user->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $this->syncVaccines($childId, $request->input('vaccines', []), $user, $request);
                $this->auditLogger->write(
                    $user,
                    'create',
                    'children',
                    $childId,
                    null,
                    $request->all(),
                    $request,
                );

                return $childId;
            });
        } catch (UniqueConstraintViolationException) {
            return ApiResponse::error('DUPLICATE', 'A patient with this code or immunization already exists.', 409);
        } catch (VaccineInventoryException $exception) {
            return ApiResponse::error($exception->errorCode, $exception->getMessage(), $exception->httpStatus);
        }
        if ($childId instanceof JsonResponse) {
            return $childId;
        }

        return ApiResponse::success($this->findPresented($childId))->setStatusCode(201);
    }

    public function show(int $id): JsonResponse
    {
        $child = $this->findRecord($id);
        if (! $child) {
            return ApiResponse::error('NOT_FOUND', 'Child record not found.', 404);
        }
        $access = $this->assertScope($child);
        if ($access !== null) {
            return $access;
        }

        return ApiResponse::success($this->decorate($child));
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $child = $this->findRecord($id);
        if (! $child) {
            return ApiResponse::error('NOT_FOUND', 'Child record not found.', 404);
        }
        $access = $this->assertScope($child);
        if ($access !== null) {
            return $access;
        }
        $validation = $this->validateChild($request->all(), false);
        if ($validation !== null) {
            return $validation;
        }
        if ($request->exists('vaccines')) {
            $validation = $this->validateVaccines($request->input('vaccines'));
            if ($validation !== null) {
                return $validation;
            }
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
            DB::transaction(function () use ($request, $child, $id, $purokId, $user): void {
                $patientError = $this->records->updatePatient((int) $child->patient_id, $request->all(), $purokId);
                if ($patientError !== null) {
                    throw new \LogicException('Patient validation changed after request validation.');
                }
                $changes = [];
                $map = [
                    'birth_date' => ['birth_date', 'birthDate'],
                    'sex' => ['sex'],
                    'address' => ['address'],
                    'contact' => ['contact'],
                    'last_visit_date' => ['last_visit_date', 'lastVisitDate'],
                    'next_visit_date' => ['next_visit_date', 'nextVisitDate'],
                    'weight_kg' => ['weight_kg', 'weight'],
                    'height_cm' => ['height_cm', 'height'],
                    'temperature_c' => ['temperature_c', 'temp'],
                    'respiratory_rate' => ['respiratory_rate', 'rr'],
                    'muac_cm' => ['muac_cm', 'muac'],
                ];
                foreach ($map as $column => $aliases) {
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
                    DB::table('children')->where('id', $id)->update($changes);
                }
                if ($request->exists('vaccines')) {
                    $this->syncVaccines($id, $request->input('vaccines'), $user, $request);
                }
                $this->auditLogger->write($user, 'update', 'children', $id, (array) $child, $request->all(), $request);
            });
        } catch (UniqueConstraintViolationException) {
            return ApiResponse::error('DUPLICATE', 'This immunization already exists for the child.', 409);
        } catch (VaccineInventoryException $exception) {
            return ApiResponse::error($exception->errorCode, $exception->getMessage(), $exception->httpStatus);
        }

        return ApiResponse::success($this->findPresented($id));
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $child = $this->findRecord($id);
        if (! $child) {
            return ApiResponse::error('NOT_FOUND', 'Child record not found.', 404);
        }
        $access = $this->assertScope($child);
        if ($access !== null) {
            return $access;
        }

        /** @var User $user */
        $user = auth()->guard('web')->user();
        DB::table('children')->where('id', $id)->update([
            'deleted_at' => now(),
            'updated_by' => $user->id,
            'updated_at' => now(),
        ]);
        $this->auditLogger->write($user, 'delete', 'children', $id, (array) $child, null, $request);

        return ApiResponse::success(['deleted' => true]);
    }

    public function immunizations(int $id): JsonResponse
    {
        $child = $this->findRecord($id);
        if (! $child) {
            return ApiResponse::error('NOT_FOUND', 'Child record not found.', 404);
        }
        $access = $this->assertScope($child);
        if ($access !== null) {
            return $access;
        }

        return ApiResponse::success($this->immunizationRows([$id])[$id] ?? []);
    }

    public function addImmunization(Request $request, int $id): JsonResponse
    {
        $child = $this->findRecord($id);
        if (! $child) {
            return ApiResponse::error('NOT_FOUND', 'Child record not found.', 404);
        }
        $access = $this->assertScope($child);
        if ($access !== null) {
            return $access;
        }

        $validation = $this->validateVaccines([array_merge($request->all(), [
            'vaccine' => $request->input('vaccine', $request->input('name')),
        ])]);
        if ($validation !== null) {
            return $validation;
        }

        /** @var User $user */
        $user = auth()->guard('web')->user();
        try {
            DB::transaction(function () use ($request, $id, $user): void {
                $this->syncVaccines($id, [$request->all()], $user, $request);
                $this->auditLogger->write(
                    $user,
                    'create',
                    'immunization_records',
                    null,
                    null,
                    $request->all(),
                    $request,
                );
            });
        } catch (UniqueConstraintViolationException) {
            return ApiResponse::error('DUPLICATE', 'This immunization already exists for the child.', 409);
        } catch (VaccineInventoryException $exception) {
            return ApiResponse::error($exception->errorCode, $exception->getMessage(), $exception->httpStatus);
        }

        return ApiResponse::success($this->findPresented($id))->setStatusCode(201);
    }

    public function updateImmunization(Request $request, int $id): JsonResponse
    {
        $record = DB::table('immunization_records as i')
            ->join('children as c', 'c.id', '=', 'i.child_id')
            ->where('i.id', $id)
            ->whereNull('c.deleted_at')
            ->first(['i.*', 'c.purok_id']);
        if (! $record) {
            return ApiResponse::error('NOT_FOUND', 'Immunization record not found.', 404);
        }
        $access = $this->assertPurok((int) $record->purok_id);
        if ($access !== null) {
            return $access;
        }

        $validator = Validator::make($request->all(), [
            'vaccine' => ['sometimes', 'required', 'string', 'max:40'],
            'dose' => ['sometimes', 'integer', 'min:1', 'max:20'],
            'scheduled_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'administered_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'status' => ['sometimes', 'in:scheduled,administered,missed'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);
        if ($validator->fails()) {
            return ApiResponse::validation($validator->errors()->messages());
        }
        $data = $validator->validated();
        /** @var User $user */
        $user = auth()->guard('web')->user();

        $hasMovement = $this->vaccineInventory->hasActiveDoseMovement($id);
        $wasAdministered = $record->status === 'administered' || $record->administered_date !== null;
        $willBeAdministered = ($data['status'] ?? null) === 'administered'
            || (array_key_exists('administered_date', $data) && $data['administered_date'] !== null);
        $reversingAdministration = in_array($data['status'] ?? null, ['scheduled', 'missed'], true)
            || (array_key_exists('administered_date', $data) && $data['administered_date'] === null);

        if ($willBeAdministered && ! $wasAdministered) {
            return ApiResponse::error(
                'USE_VACCINE_INVENTORY',
                'Record new vaccine administrations through the inventory-backed administration endpoint.',
                422,
            );
        }
        if ($reversingAdministration && $wasAdministered && $this->hasLaterAdministeredDose($record)) {
            return ApiResponse::error('LATER_DOSE_EXISTS', 'A later dose is already administered. Correct later doses first.', 409);
        }
        if ($willBeAdministered && $hasMovement
            && (($data['vaccine'] ?? $record->vaccine) !== $record->vaccine
                || (int) ($data['dose'] ?? $record->dose) !== (int) $record->dose
                || ($data['administered_date'] ?? $record->administered_date) !== $record->administered_date)) {
            return ApiResponse::error('IMMUNIZATION_MOVEMENT_LOCKED', 'Reverse this recorded administration before changing its vaccine, dose, or date.', 409);
        }
        if ($willBeAdministered && $wasAdministered && ! $hasMovement
            && (($data['administered_date'] ?? $record->administered_date) !== $record->administered_date
                || ($data['vaccine'] ?? $record->vaccine) !== $record->vaccine
                || (int) ($data['dose'] ?? $record->dose) !== (int) $record->dose)) {
            return ApiResponse::error('LEGACY_ADMINISTRATION_UNTRACKED', 'This older administration has no stock movement. Do not record it again as a new dose.', 409);
        }
        if (array_key_exists('administered_date', $data) && $data['administered_date'] !== null
            && $data['administered_date'] > now()->toDateString()) {
            return ApiResponse::validation(['administered_date' => ['Administration date cannot be in the future.']]);
        }
        if ($willBeAdministered && $reversingAdministration) {
            return ApiResponse::validation(['status' => ['Choose either an administered status or a reversal status.']]);
        }
        if ($willBeAdministered) {
            $data['status'] = 'administered';
            $data['administered_date'] ??= $record->administered_date;
        } elseif ($reversingAdministration) {
            $data['status'] ??= 'scheduled';
            $data['administered_date'] = null;
        }

        try {
            DB::transaction(function () use ($data, $id, $user, $request, $record, $hasMovement, $reversingAdministration): void {
                if ($reversingAdministration && $hasMovement) {
                    $this->vaccineInventory->reverseDose(
                        $id,
                        'Immunization record changed to '.$data['status'].'.',
                        $user,
                        $request,
                    );
                }
                if ($data !== []) {
                    $data['updated_at'] = now();
                    DB::table('immunization_records')->where('id', $id)->update($data);
                }
                $this->auditLogger->write($user, 'update', 'immunization_records', $id, (array) $record, $data, $request);
            });
        } catch (VaccineInventoryException $exception) {
            return ApiResponse::error($exception->errorCode, $exception->getMessage(), $exception->httpStatus);
        } catch (UniqueConstraintViolationException) {
            return ApiResponse::error('DUPLICATE', 'This immunization already exists for the child.', 409);
        }

        return ApiResponse::success(['updated' => true]);
    }

    public function deleteImmunization(Request $request, int $id): JsonResponse
    {
        $record = DB::table('immunization_records as i')
            ->join('children as c', 'c.id', '=', 'i.child_id')
            ->where('i.id', $id)
            ->whereNull('c.deleted_at')
            ->first(['i.*', 'c.purok_id']);
        if (! $record) {
            return ApiResponse::error('NOT_FOUND', 'Immunization record not found.', 404);
        }
        $access = $this->assertPurok((int) $record->purok_id);
        if ($access !== null) {
            return $access;
        }

        /** @var User $user */
        $user = auth()->guard('web')->user();
        if ($this->hasLaterAdministeredDose($record)) {
            return ApiResponse::error('LATER_DOSE_EXISTS', 'A later dose is already administered. Correct later doses first.', 409);
        }
        $movementExists = $this->vaccineInventory->hasLinkedDoseMovement($id);
        if ($movementExists) {
            try {
                DB::transaction(function () use ($id, $record, $user, $request): void {
                    $this->vaccineInventory->reverseDose(
                        $id,
                        'Immunization record deleted by authorized user.',
                        $user,
                        $request,
                    );
                    DB::table('immunization_records')->where('id', $id)->update([
                        'status' => 'missed',
                        'administered_date' => null,
                        'updated_at' => now(),
                    ]);
                    $this->auditLogger->write($user, 'reverse', 'immunization_records', $id, (array) $record, [
                        'status' => 'missed',
                        'administered_date' => null,
                        'stock_reversed' => true,
                    ], $request);
                });
            } catch (VaccineInventoryException $exception) {
                return ApiResponse::error($exception->errorCode, $exception->getMessage(), $exception->httpStatus);
            }

            return ApiResponse::success(['deleted' => false, 'reversed' => true]);
        }

        DB::table('immunization_records')->where('id', $id)->delete();
        $this->auditLogger->write($user, 'delete', 'immunization_records', $id, (array) $record, null, $request);

        return ApiResponse::success(['deleted' => true]);
    }

    private function baseQuery(): Builder
    {
        return DB::table('children as c')
            ->join('patients as p', 'p.id', '=', 'c.patient_id')
            ->leftJoin('patients as gp', 'gp.id', '=', 'c.guardian_patient_id')
            ->join('puroks as pk', 'pk.id', '=', 'c.purok_id')
            ->select([
                'c.*',
                'p.patient_code',
                'p.full_name',
                'p.contact as patient_contact',
                'gp.full_name as guardian_name',
                'pk.purok_key',
                'pk.name as purok_name',
            ]);
    }

    private function findRecord(int $id): ?object
    {
        return $this->baseQuery()->where('c.id', $id)->whereNull('c.deleted_at')->first();
    }

    private function findPresented(int $id): array
    {
        $child = $this->findRecord($id);

        return $child ? $this->decorate($child) : [];
    }

    private function decorate(object $child): array
    {
        $row = (array) $child;
        $immunizations = $this->immunizationRows([(int) $child->id])[(int) $child->id] ?? [];
        $row['immunizations'] = $immunizations;
        $row['vaccines'] = array_values(array_unique(array_column($immunizations, 'vaccine')));

        return $row;
    }

    private function immunizationRows(array $childIds): array
    {
        $rows = DB::table('immunization_records')
            ->whereIn('child_id', $childIds)
            ->orderBy('vaccine')
            ->orderBy('dose')
            ->get();
        $grouped = [];
        $today = now()->toDateString();
        foreach ($rows as $record) {
            $row = (array) $record;
            if ($row['status'] === 'administered' || $row['administered_date'] !== null) {
                $row['monitoring_status'] = 'completed';
            } elseif ($row['scheduled_date'] !== null && $row['scheduled_date'] < $today) {
                $row['monitoring_status'] = 'overdue';
            } elseif ($row['scheduled_date'] === $today) {
                $row['monitoring_status'] = 'due';
            } else {
                $row['monitoring_status'] = 'scheduled';
            }
            $grouped[(int) $row['child_id']][] = $row;
        }

        return $grouped;
    }

    private function assertScope(object $child): ?JsonResponse
    {
        return $this->assertPurok((int) $child->purok_id);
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

    private function hasLaterAdministeredDose(object $record): bool
    {
        return DB::table('immunization_records')
            ->where('child_id', $record->child_id)
            ->whereRaw('UPPER(vaccine) = ?', [strtoupper((string) $record->vaccine)])
            ->where('dose', '>', (int) $record->dose)
            ->where('status', 'administered')
            ->whereNotNull('administered_date')
            ->exists();
    }

    private function validateChild(array $data, bool $creating): ?JsonResponse
    {
        $rules = [
            'sex' => ['sometimes', 'in:Male,Female,Unknown'],
            'name' => ['sometimes', 'required', 'string', 'max:191'],
            'full_name' => ['sometimes', 'required', 'string', 'max:191'],
            'birth_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'birthDate' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'last_visit_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'lastVisitDate' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'next_visit_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'nextVisitDate' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'weight_kg' => ['sometimes', 'nullable', 'numeric', 'between:0.1,300'],
            'weight' => ['sometimes', 'nullable', 'numeric', 'between:0.1,300'],
            'height_cm' => ['sometimes', 'nullable', 'numeric', 'between:20,250'],
            'height' => ['sometimes', 'nullable', 'numeric', 'between:20,250'],
            'temperature_c' => ['sometimes', 'nullable', 'numeric', 'between:25,45'],
            'temp' => ['sometimes', 'nullable', 'numeric', 'between:25,45'],
            'respiratory_rate' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:200'],
            'rr' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:200'],
            'muac_cm' => ['sometimes', 'nullable', 'numeric', 'between:1,100'],
            'muac' => ['sometimes', 'nullable', 'numeric', 'between:1,100'],
        ];
        if ($creating) {
            $rules['name'] = ['required_without:full_name', 'string', 'max:191'];
            $rules['full_name'] = ['required_without:name', 'string', 'max:191'];
        }
        $validator = Validator::make($data, $rules);

        return $validator->fails() ? ApiResponse::validation($validator->errors()->messages()) : null;
    }

    private function validateVaccines(mixed $vaccines): ?JsonResponse
    {
        if (! is_array($vaccines)) {
            return ApiResponse::validation(['vaccines' => ['Vaccines must be an array.']]);
        }
        foreach ($vaccines as $index => $vaccine) {
            if (is_string($vaccine)) {
                if (trim($vaccine) === '' || mb_strlen($vaccine) > 40) {
                    return ApiResponse::validation(["vaccines.$index" => ['Vaccine name is required and must be at most 40 characters.']]);
                }

                continue;
            }
            if (
                ! is_array($vaccine)
                || trim((string) ($vaccine['vaccine'] ?? $vaccine['name'] ?? '')) === ''
                || mb_strlen((string) ($vaccine['vaccine'] ?? $vaccine['name'] ?? '')) > 40
            ) {
                return ApiResponse::validation(["vaccines.$index.vaccine" => ['Vaccine name is required.']]);
            }
            if (
                filter_var($vaccine['dose'] ?? 1, FILTER_VALIDATE_INT) === false
                || (int) ($vaccine['dose'] ?? 1) < 1
                || (int) ($vaccine['dose'] ?? 1) > 20
            ) {
                return ApiResponse::validation(["vaccines.$index.dose" => ['Dose must be between 1 and 20.']]);
            }
            foreach (['scheduled_date', 'administered_date', 'date'] as $dateField) {
                if (isset($vaccine[$dateField]) && $vaccine[$dateField] !== '' && ! $this->records->isDate($vaccine[$dateField])) {
                    return ApiResponse::validation(["vaccines.$index.$dateField" => ['Must be a valid date (YYYY-MM-DD).']]);
                }
            }
            $administeredDate = $vaccine['administered_date'] ?? $vaccine['date'] ?? null;
            $status = $vaccine['status'] ?? ($administeredDate ? 'administered' : 'scheduled');
            if (! in_array($status, ['scheduled', 'administered', 'missed'], true)) {
                return ApiResponse::validation(["vaccines.$index.status" => ['Select a valid immunization status.']]);
            }
            if ($status === 'administered' && empty($administeredDate)) {
                return ApiResponse::validation(["vaccines.$index.administered_date" => ['An administration date is required.']]);
            }
            if ($administeredDate && $status !== 'administered') {
                return ApiResponse::validation(["vaccines.$index.status" => ['An administration date requires administered status.']]);
            }
            if ($status === 'administered') {
                return ApiResponse::error(
                    'USE_VACCINE_INVENTORY',
                    'Record administered doses through the inventory-backed administration endpoint.',
                    422,
                );
            }
            if ($administeredDate && $administeredDate > now()->toDateString()) {
                return ApiResponse::validation(["vaccines.$index.administered_date" => ['Administration date cannot be in the future.']]);
            }
        }

        return null;
    }

    private function guardianId(array $data): int|null|JsonResponse
    {
        $guardianId = (int) ($data['guardian_patient_id'] ?? 0);
        if ($guardianId <= 0) {
            $guardianName = trim((string) ($data['guardian_name'] ?? $data['motherGuardian'] ?? ''));
            if ($guardianName !== '') {
                $guardianId = (int) (DB::table('patients')
                    ->where('full_name', $guardianName)
                    ->where('patient_type', 'Mother')
                    ->whereNull('deleted_at')
                    ->value('id') ?? 0);
            }
        }
        if ($guardianId <= 0) {
            return null;
        }
        if (! DB::table('patients')->where('id', $guardianId)->where('patient_type', 'Mother')->whereNull('deleted_at')->exists()) {
            return ApiResponse::validation(['guardian_patient_id' => ['Guardian must be an existing mother record.']]);
        }

        return $guardianId;
    }

    private function syncVaccines(int $childId, array $vaccines, User $user, Request $request): void
    {
        foreach ($vaccines as $vaccine) {
            $name = is_array($vaccine)
                ? trim((string) ($vaccine['vaccine'] ?? $vaccine['name'] ?? ''))
                : trim((string) $vaccine);
            $dose = (int) (is_array($vaccine) ? ($vaccine['dose'] ?? 1) : 1);
            $scheduled = is_array($vaccine) ? ($vaccine['scheduled_date'] ?? null) : null;
            $administered = is_array($vaccine) ? ($vaccine['administered_date'] ?? $vaccine['date'] ?? null) : null;
            $identity = ['child_id' => $childId, 'vaccine' => $name, 'dose' => $dose];
            $record = DB::table('immunization_records')->where($identity)->lockForUpdate()->first();
            if (! is_array($vaccine)) {
                if ($record === null) {
                    DB::table('immunization_records')->insert($identity + [
                        'scheduled_date' => null,
                        'administered_date' => null,
                        'status' => 'scheduled',
                        'created_by' => $user->id,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }

                continue;
            }

            $status = $vaccine['status'] ?? ($administered ? 'administered' : 'scheduled');
            if ($status === 'administered') {
                throw new VaccineInventoryException(
                    'Record administered doses through the inventory-backed administration endpoint.',
                    'USE_VACCINE_INVENTORY',
                    422,
                );
            }

            if ($record !== null) {
                $hasMovement = $this->vaccineInventory->hasActiveDoseMovement((int) $record->id);
                if (($record->status === 'administered' || $record->administered_date !== null)
                    && ! array_key_exists('status', $vaccine)) {
                    continue;
                }
                if ($hasMovement && in_array($status, ['scheduled', 'missed'], true)) {
                    if ($this->hasLaterAdministeredDose($record)) {
                        throw new VaccineInventoryException(
                            'A later dose is already administered. Correct later doses first.',
                            'LATER_DOSE_EXISTS',
                            409,
                        );
                    }
                    $this->vaccineInventory->reverseDose(
                        (int) $record->id,
                        'Immunization record status changed to '.$status.'.',
                        $user,
                        $request,
                    );
                }
                DB::table('immunization_records')->where('id', $record->id)->update([
                    'scheduled_date' => $scheduled ?: null,
                    'administered_date' => null,
                    'status' => $status,
                    'notes' => $vaccine['notes'] ?? $record->notes,
                    'updated_at' => now(),
                ]);
            } else {
                DB::table('immunization_records')->insert($identity + [
                    'scheduled_date' => $scheduled ?: null,
                    'administered_date' => null,
                    'status' => $status,
                    'notes' => $vaccine['notes'] ?? null,
                    'created_by' => $user->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }
}

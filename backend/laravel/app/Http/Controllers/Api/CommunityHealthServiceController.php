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

class CommunityHealthServiceController extends Controller
{
    private const SERVICES = [
        'tuli' => [
            'type' => 'tuli',
            'table' => 'tuli_service_records',
            'date' => 'service_date',
            'statuses' => ['registered', 'scheduled', 'completed', 'cancelled', 'voided'],
        ],
        'dental' => [
            'type' => 'dental',
            'table' => 'dental_service_records',
            'date' => 'service_date',
            'statuses' => ['registered', 'scheduled', 'completed', 'cancelled', 'voided'],
        ],
        'blood-letting' => [
            'type' => 'blood_donation',
            'table' => 'blood_donation_records',
            'date' => 'donation_date',
            'statuses' => ['registered', 'scheduled', 'donated', 'deferred', 'cancelled', 'voided'],
        ],
        'free-medicine' => [
            'type' => 'free_medicine',
            'table' => 'medicine_distribution_records',
            'date' => 'distribution_date',
            'statuses' => ['completed', 'reversed'],
        ],
        'family-planning' => [
            'type' => 'family_planning',
            'table' => 'family_planning_records',
            'date' => 'service_date',
            'statuses' => ['registered', 'scheduled', 'completed', 'cancelled', 'voided'],
        ],
    ];

    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly HealthRecordSupport $records,
        private readonly PurokAccess $purokAccess,
    ) {}

    public function beneficiaries(Request $request, string $service): JsonResponse
    {
        $definition = $this->definition($service);
        if ($definition instanceof JsonResponse) {
            return $definition;
        }
        $user = $this->actor();
        if ($user instanceof JsonResponse) {
            return $user;
        }
        $validator = Validator::make($request->query(), [
            'q' => ['sometimes', 'string', 'max:191'],
            'status' => ['sometimes', 'in:active,inactive,withdrawn'],
            'purok_id' => ['sometimes', 'integer', 'min:1'],
            'start_date' => ['sometimes', 'date_format:Y-m-d'],
            'end_date' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        if ($validator->fails()) {
            return ApiResponse::validation($validator->errors()->messages());
        }

        $query = DB::table('community_service_beneficiaries as b')
            ->join('patients as p', 'p.id', '=', 'b.patient_id')
            ->join('puroks as pk', 'pk.id', '=', 'b.registered_purok_id')
            ->where('b.service_type', $definition['type'])
            ->whereNull('p.deleted_at')
            ->whereIn('b.registered_purok_id', $this->purokAccess->idsFor($user));

        $filters = $validator->validated();
        $access = $this->applyPurokFilter($query, $filters['purok_id'] ?? null, $user, 'b.registered_purok_id');
        if ($access !== null) {
            return $access;
        }
        if (! empty($filters['status'])) {
            $query->where('b.status', $filters['status']);
        }
        if (! empty($filters['q'])) {
            $like = '%'.trim($filters['q']).'%';
            $query->where(function ($subquery) use ($like): void {
                $subquery->where('p.full_name', 'like', $like)
                    ->orWhere('p.patient_code', 'like', $like)
                    ->orWhere('p.sex', 'like', $like)
                    ->orWhere('p.address', 'like', $like)
                    ->orWhere('pk.name', 'like', $like);
            });
        }
        if (! empty($filters['start_date'])) {
            $query->whereDate('b.registered_at', '>=', $filters['start_date']);
        }
        if (! empty($filters['end_date'])) {
            $query->whereDate('b.registered_at', '<=', $filters['end_date']);
        }

        [$page, $perPage, $offset] = $this->records->pagination($filters);
        $total = (clone $query)->count('b.id');
        $rows = $query->orderByDesc('b.registered_at')->orderByDesc('b.id')
            ->offset($offset)->limit($perPage)->get([
                'b.id',
                'b.service_type',
                'b.patient_id',
                'p.patient_code',
                'p.full_name as patient_name',
                'p.sex',
                'p.birth_date',
                'p.address',
                'b.registered_purok_id as purok_id',
                'pk.name as purok_name',
                'b.status',
                'b.registered_at',
            ]);

        return ApiResponse::success($rows->map(static fn (object $row): array => (array) $row)->all(), [
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
        ]);
    }

    public function registerBeneficiary(Request $request, string $service): JsonResponse
    {
        $definition = $this->definition($service);
        if ($definition instanceof JsonResponse) {
            return $definition;
        }
        $user = $this->actor();
        if ($user instanceof JsonResponse) {
            return $user;
        }
        $validator = Validator::make($request->all(), [
            'patient_id' => ['required', 'integer', 'min:1'],
            'registered_at' => ['sometimes', 'date_format:Y-m-d'],
        ]);
        if ($validator->fails()) {
            return ApiResponse::validation($validator->errors()->messages());
        }

        $data = $validator->validated();
        $patient = DB::table('patients')->where('id', $data['patient_id'])
            ->whereNull('deleted_at')->first(['id', 'purok_id']);
        if (! $patient) {
            return ApiResponse::error('NOT_FOUND', 'Select an existing, active patient.', 404);
        }
        if (! $patient->purok_id || ! $this->purokAccess->contains($user, (int) $patient->purok_id)) {
            return ApiResponse::error('FORBIDDEN', 'You do not have access to this patient’s Purok.', 403);
        }

        try {
            $id = DB::transaction(function () use ($data, $definition, $patient, $user, $request): int {
                $id = (int) DB::table('community_service_beneficiaries')->insertGetId([
                    'service_type' => $definition['type'],
                    'patient_id' => $patient->id,
                    'registered_purok_id' => $patient->purok_id,
                    'status' => 'active',
                    'registered_at' => $data['registered_at'] ?? today()->toDateString(),
                    'created_by' => $user->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $this->auditLogger->write(
                    $user,
                    'create',
                    'community_service_beneficiaries',
                    $id,
                    null,
                    ['service_type' => $definition['type'], 'patient_id' => $patient->id],
                    $request,
                );

                return $id;
            });
        } catch (UniqueConstraintViolationException) {
            return ApiResponse::error('DUPLICATE', 'This patient is already registered for this service.', 409);
        }

        return ApiResponse::success($this->findBeneficiary($id, $definition), ['created' => true])->setStatusCode(201);
    }

    public function updateBeneficiary(Request $request, string $service, int $id): JsonResponse
    {
        $definition = $this->definition($service);
        if ($definition instanceof JsonResponse) {
            return $definition;
        }
        $user = $this->actor();
        if ($user instanceof JsonResponse) {
            return $user;
        }
        $beneficiary = $this->findBeneficiaryRow($id, $definition);
        if (! $beneficiary) {
            return ApiResponse::error('NOT_FOUND', 'Service beneficiary not found.', 404);
        }
        if (! $this->purokAccess->contains($user, (int) $beneficiary->registered_purok_id)) {
            return ApiResponse::error('FORBIDDEN', 'You do not have access to this service beneficiary.', 403);
        }
        $validator = Validator::make($request->all(), [
            'status' => ['required', 'in:active,inactive,withdrawn'],
        ]);
        if ($validator->fails()) {
            return ApiResponse::validation($validator->errors()->messages());
        }

        $old = ['status' => $beneficiary->status];
        $new = ['status' => $validator->validated()['status']];
        DB::transaction(function () use ($user, $id, $old, $new, $request): void {
            DB::table('community_service_beneficiaries')->where('id', $id)->update([
                'status' => $new['status'],
                'updated_at' => now(),
            ]);
            $this->auditLogger->write($user, 'update', 'community_service_beneficiaries', $id, $old, $new, $request);
        });

        return ApiResponse::success($this->findBeneficiary($id, $definition));
    }

    public function withdrawBeneficiary(Request $request, string $service, int $id): JsonResponse
    {
        return $this->updateBeneficiary($request->merge(['status' => 'withdrawn']), $service, $id);
    }

    public function records(Request $request, string $service): JsonResponse
    {
        $definition = $this->definition($service);
        if ($definition instanceof JsonResponse) {
            return $definition;
        }
        $user = $this->actor();
        if ($user instanceof JsonResponse) {
            return $user;
        }
        $validator = Validator::make($request->query(), [
            'q' => ['sometimes', 'string', 'max:191'],
            'status' => ['sometimes', 'string', 'max:24'],
            'purok_id' => ['sometimes', 'integer', 'min:1'],
            'start_date' => ['sometimes', 'date_format:Y-m-d'],
            'end_date' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        if ($validator->fails()) {
            return ApiResponse::validation($validator->errors()->messages());
        }

        $query = $this->recordQuery($definition)
            ->whereIn('e.purok_id', $this->purokAccess->idsFor($user));
        $filters = $validator->validated();
        $access = $this->applyPurokFilter($query, $filters['purok_id'] ?? null, $user, 'e.purok_id');
        if ($access !== null) {
            return $access;
        }
        if (! empty($filters['status'])) {
            if (! in_array($filters['status'], $definition['statuses'], true)) {
                return ApiResponse::validation(['status' => ['The selected status is invalid for this service.']]);
            }
            $query->where('e.status', $filters['status']);
        }
        if (! empty($filters['q'])) {
            $search = trim($filters['q']);
            $like = '%'.$search.'%';
            $query->where(function ($subquery) use ($like, $search, $definition): void {
                $subquery->where('p.full_name', 'like', $like)
                    ->orWhere('p.patient_code', 'like', $like)
                    ->orWhere('p.sex', 'like', $like)
                    ->orWhere('p.address', 'like', $like)
                    ->orWhere('pk.name', 'like', $like);
                if ($definition['type'] === 'blood_donation' && ctype_digit($search)) {
                    $age = (int) $search;
                    $latestBirthDate = today()->subYears($age)->toDateString();
                    $earliestBirthDate = today()->subYears($age + 1)->addDay()->toDateString();
                    $subquery->orWhereBetween('p.birth_date', [$earliestBirthDate, $latestBirthDate]);
                }
            });
        }
        if (! empty($filters['start_date'])) {
            $query->whereDate('e.'.$definition['date'], '>=', $filters['start_date']);
        }
        if (! empty($filters['end_date'])) {
            $query->whereDate('e.'.$definition['date'], '<=', $filters['end_date']);
        }

        [$page, $perPage, $offset] = $this->records->pagination($filters);
        $total = (clone $query)->count('e.id');
        $rows = $query->orderByDesc('e.'.$definition['date'])->orderByDesc('e.id')
            ->offset($offset)->limit($perPage)->get();

        return ApiResponse::success($rows->map(fn (object $row): array => $this->presentRecord($row, $definition))->all(), [
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
        ]);
    }

    public function storeRecord(Request $request, string $service): JsonResponse
    {
        $definition = $this->definition($service);
        if ($definition instanceof JsonResponse) {
            return $definition;
        }
        $user = $this->actor();
        if ($user instanceof JsonResponse) {
            return $user;
        }
        $validator = Validator::make($request->all(), $this->recordRules($service));
        if ($validator->fails()) {
            return ApiResponse::validation($validator->errors()->messages());
        }
        $data = $validator->validated();
        $beneficiary = $this->writableBeneficiary((int) $data['beneficiary_id'], $definition, $user);
        if ($beneficiary instanceof JsonResponse) {
            return $beneficiary;
        }

        try {
            $id = DB::transaction(function () use ($service, $definition, $data, $beneficiary, $user, $request): int|JsonResponse {
                if ($service === 'free-medicine') {
                    return $this->createMedicineDistribution($data, $beneficiary, $user, $request);
                }

                $row = $this->serviceRecordValues($service, $data, $beneficiary, $user);
                $id = (int) DB::table($definition['table'])->insertGetId($row);
                $this->auditLogger->write(
                    $user,
                    'create',
                    $definition['table'],
                    $id,
                    null,
                    ['beneficiary_id' => $beneficiary->id, 'status' => $row['status']],
                    $request,
                );

                return $id;
            });
        } catch (UniqueConstraintViolationException) {
            return ApiResponse::error('DUPLICATE', 'A matching service record already exists.', 409);
        }
        if ($id instanceof JsonResponse) {
            return $id;
        }

        return ApiResponse::success($this->findRecord($id, $definition), ['created' => true])->setStatusCode(201);
    }

    public function updateRecord(Request $request, string $service, int $id): JsonResponse
    {
        $definition = $this->definition($service);
        if ($definition instanceof JsonResponse) {
            return $definition;
        }
        $user = $this->actor();
        if ($user instanceof JsonResponse) {
            return $user;
        }
        $record = $this->findRecordRow($id, $definition);
        if (! $record) {
            return ApiResponse::error('NOT_FOUND', 'Service record not found.', 404);
        }
        if (! $this->purokAccess->contains($user, (int) $record->purok_id)) {
            return ApiResponse::error('FORBIDDEN', 'You do not have access to this service record.', 403);
        }
        if (($record->status ?? null) === 'voided' || ($record->status ?? null) === 'reversed') {
            return ApiResponse::error('CONFLICT', 'Voided or reversed records cannot be edited.', 409);
        }
        $rules = $this->recordUpdateRules($service);
        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            return ApiResponse::validation($validator->errors()->messages());
        }
        $changes = $validator->validated();
        if ($service === 'blood-letting' && ($changes['status'] ?? $record->status) === 'donated') {
            if (($changes['donated_ml'] ?? $record->donated_ml) === null || (int) ($changes['donated_ml'] ?? $record->donated_ml) < 1) {
                return ApiResponse::validation(['donated_ml' => ['Required when status is donated.']]);
            }
            if (empty($changes['donation_date'] ?? $record->donation_date)) {
                return ApiResponse::validation(['donation_date' => ['Required when status is donated.']]);
            }
        }

        $old = $this->auditSnapshot($record);
        DB::transaction(function () use ($definition, $id, $changes, $user, $request, $old): void {
            if ($definition['table'] !== 'medicine_distribution_records') {
                $changes['updated_at'] = now();
            }
            DB::table($definition['table'])->where('id', $id)->update($changes);
            $this->auditLogger->write($user, 'update', $definition['table'], $id, $old, $this->auditSnapshot((object) $changes), $request);
        });

        return ApiResponse::success($this->findRecord($id, $definition));
    }

    public function voidRecord(Request $request, string $service, int $id): JsonResponse
    {
        $definition = $this->definition($service);
        if ($definition instanceof JsonResponse) {
            return $definition;
        }
        $user = $this->actor();
        if ($user instanceof JsonResponse) {
            return $user;
        }
        $validator = Validator::make($request->all(), [
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);
        if ($validator->fails()) {
            return ApiResponse::validation($validator->errors()->messages());
        }
        $record = $this->findRecordRow($id, $definition);
        if (! $record) {
            return ApiResponse::error('NOT_FOUND', 'Service record not found.', 404);
        }
        if (! $this->purokAccess->contains($user, (int) $record->purok_id)) {
            return ApiResponse::error('FORBIDDEN', 'You do not have access to this service record.', 403);
        }
        if ($record->status === 'voided' || $record->status === 'reversed') {
            return ApiResponse::error('CONFLICT', 'This service record has already been voided or reversed.', 409);
        }

        $reason = trim($validator->validated()['reason']);
        if ($service !== 'free-medicine') {
            $old = $this->auditSnapshot($record);
            DB::transaction(function () use ($definition, $id, $reason, $user, $request, $old): void {
                DB::table($definition['table'])->where('id', $id)->update([
                    'status' => 'voided',
                    'void_reason' => $reason,
                    'voided_at' => now(),
                    'voided_by' => $user->id,
                    'updated_at' => now(),
                ]);
                $this->auditLogger->write(
                    $user,
                    'void',
                    $definition['table'],
                    $id,
                    $old,
                    ['status' => 'voided', 'reason' => $reason],
                    $request,
                );
            });

            return ApiResponse::success($this->findRecord($id, $definition));
        }

        return $this->reverseMedicineDistribution($record, $definition, $reason, $user, $request);
    }

    public function medicineLots(Request $request): JsonResponse
    {
        $user = $this->actor();
        if ($user instanceof JsonResponse) {
            return $user;
        }
        $lots = DB::table('inventory_lots as l')
            ->join('inventory_items as i', 'i.id', '=', 'l.item_id')
            ->where('i.category', 'medicine')
            ->where('i.status', 'active')
            ->where('l.status', 'active')
            ->where('l.on_hand_units', '>', 0)
            ->where(function ($query): void {
                $query->whereNull('l.expiry_date')->orWhereDate('l.expiry_date', '>=', today()->toDateString());
            })
            ->orderBy('i.name')
            ->orderBy('l.expiry_date')
            ->get([
                'l.id as lot_id',
                'i.id as item_id',
                'i.item_code',
                'i.name as item_name',
                'i.stock_unit',
                'l.batch_code',
                'l.expiry_date',
                'l.on_hand_units',
            ]);

        return ApiResponse::success($lots->map(static fn (object $row): array => (array) $row)->all());
    }

    private function recordRules(string $service): array
    {
        $base = [
            'beneficiary_id' => ['required', 'integer', 'min:1'],
            'location' => ['required', 'string', 'max:191'],
        ];

        return match ($service) {
            'tuli' => $base + [
                'service_date' => ['required', 'date_format:Y-m-d'],
                'status' => ['required', 'in:registered,scheduled,completed,cancelled'],
                'procedure_notes' => ['nullable', 'string', 'max:10000'],
            ],
            'dental' => $base + [
                'service_date' => ['required', 'date_format:Y-m-d'],
                'procedure_name' => ['required', 'string', 'max:120'],
                'status' => ['required', 'in:registered,scheduled,completed,cancelled'],
                'treatment_notes' => ['nullable', 'string', 'max:10000'],
            ],
            'blood-letting' => $base + [
                'donation_date' => ['nullable', 'date_format:Y-m-d', 'required_if:status,donated'],
                'status' => ['required', 'in:registered,scheduled,donated,deferred,cancelled'],
                'blood_group' => ['nullable', 'in:A+,A-,B+,B-,AB+,AB-,O+,O-'],
                'donated_ml' => ['nullable', 'integer', 'min:1', 'max:1000', 'required_if:status,donated'],
            ],
            'free-medicine' => $base + [
                'inventory_lot_id' => ['required', 'integer', 'min:1'],
                'quantity' => ['required', 'numeric', 'gt:0', 'max:100000'],
                'distribution_date' => ['required', 'date_format:Y-m-d'],
                'notes' => ['nullable', 'string', 'max:500'],
            ],
            'family-planning' => $base + [
                'service_date' => ['required', 'date_format:Y-m-d'],
                'method' => ['required', 'string', 'max:120'],
                'status' => ['required', 'in:registered,scheduled,completed,cancelled'],
                'quantity' => ['nullable', 'numeric', 'gt:0', 'max:100000'],
                'notes' => ['nullable', 'string', 'max:10000'],
            ],
            default => [],
        };
    }

    private function recordUpdateRules(string $service): array
    {
        return match ($service) {
            'tuli' => [
                'service_date' => ['sometimes', 'date_format:Y-m-d'],
                'location' => ['sometimes', 'required', 'string', 'max:191'],
                'status' => ['sometimes', 'in:registered,scheduled,completed,cancelled'],
                'procedure_notes' => ['sometimes', 'nullable', 'string', 'max:10000'],
            ],
            'dental' => [
                'service_date' => ['sometimes', 'date_format:Y-m-d'],
                'location' => ['sometimes', 'required', 'string', 'max:191'],
                'procedure_name' => ['sometimes', 'required', 'string', 'max:120'],
                'status' => ['sometimes', 'in:registered,scheduled,completed,cancelled'],
                'treatment_notes' => ['sometimes', 'nullable', 'string', 'max:10000'],
            ],
            'blood-letting' => [
                'donation_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
                'location' => ['sometimes', 'required', 'string', 'max:191'],
                'status' => ['sometimes', 'in:registered,scheduled,donated,deferred,cancelled'],
                'blood_group' => ['sometimes', 'nullable', 'in:A+,A-,B+,B-,AB+,AB-,O+,O-'],
                'donated_ml' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000'],
            ],
            'free-medicine' => [
                'distribution_date' => ['sometimes', 'required', 'date_format:Y-m-d'],
                'location' => ['sometimes', 'required', 'string', 'max:191'],
                'notes' => ['sometimes', 'nullable', 'string', 'max:500'],
            ],
            'family-planning' => [
                'service_date' => ['sometimes', 'date_format:Y-m-d'],
                'method' => ['sometimes', 'required', 'string', 'max:120'],
                'location' => ['sometimes', 'required', 'string', 'max:191'],
                'status' => ['sometimes', 'in:registered,scheduled,completed,cancelled'],
                'quantity' => ['sometimes', 'nullable', 'numeric', 'gt:0', 'max:100000'],
                'notes' => ['sometimes', 'nullable', 'string', 'max:10000'],
            ],
            default => [],
        };
    }

    private function serviceRecordValues(string $service, array $data, object $beneficiary, User $user): array
    {
        $values = [
            'beneficiary_id' => $beneficiary->id,
            'service_type' => $beneficiary->service_type,
            'purok_id' => $beneficiary->registered_purok_id,
            'location' => trim($data['location']),
            'created_at' => now(),
            'updated_at' => now(),
        ];

        return match ($service) {
            'tuli' => $values + [
                'service_date' => $data['service_date'],
                'status' => $data['status'],
                'procedure_notes' => $data['procedure_notes'] ?? null,
                'performed_by' => $user->id,
            ],
            'dental' => $values + [
                'service_date' => $data['service_date'],
                'procedure_name' => trim($data['procedure_name']),
                'status' => $data['status'],
                'treatment_notes' => $data['treatment_notes'] ?? null,
                'performed_by' => $user->id,
            ],
            'blood-letting' => $values + [
                'donation_date' => $data['donation_date'] ?? null,
                'status' => $data['status'],
                'blood_group' => $data['blood_group'] ?? null,
                'donated_ml' => $data['donated_ml'] ?? null,
                'recorded_by' => $user->id,
            ],
            'family-planning' => $values + [
                'service_date' => $data['service_date'],
                'method' => trim($data['method']),
                'status' => $data['status'],
                'quantity' => $data['quantity'] ?? null,
                'notes' => $data['notes'] ?? null,
                'recorded_by' => $user->id,
            ],
            default => [],
        };
    }

    private function createMedicineDistribution(array $data, object $beneficiary, User $user, Request $request): int|JsonResponse
    {
        $lot = DB::table('inventory_lots as l')
            ->join('inventory_items as i', 'i.id', '=', 'l.item_id')
            ->where('l.id', $data['inventory_lot_id'])
            ->where('i.category', 'medicine')
            ->where('i.status', 'active')
            ->where('l.status', 'active')
            ->lockForUpdate()
            ->first([
                'l.id',
                'l.item_id',
                'l.expiry_date',
                'l.on_hand_units',
                'i.stock_unit',
            ]);
        if (! $lot) {
            return ApiResponse::error('NOT_FOUND', 'Active medicine stock lot not found.', 404);
        }

        $quantity = (float) $data['quantity'];
        if ($lot->expiry_date && $lot->expiry_date < $data['distribution_date']) {
            return ApiResponse::validation(['inventory_lot_id' => ['The selected lot is expired on the distribution date.']]);
        }
        if ((float) $lot->on_hand_units + 0.000001 < $quantity) {
            return ApiResponse::error('INSUFFICIENT_STOCK', 'The selected medicine lot does not have enough stock.', 409);
        }

        DB::table('inventory_lots')->where('id', $lot->id)->decrement('on_hand_units', $quantity);
        $movementId = (int) DB::table('inventory_movements')->insertGetId([
            'item_id' => $lot->item_id,
            'lot_id' => $lot->id,
            'movement_type' => 'distributed',
            'quantity_delta' => -$quantity,
            'moved_at' => $data['distribution_date'].' 12:00:00',
            'notes' => $data['notes'] ?? null,
            'created_by' => $user->id,
            'created_at' => now(),
        ]);
        $id = (int) DB::table('medicine_distribution_records')->insertGetId([
            'beneficiary_id' => $beneficiary->id,
            'service_type' => 'free_medicine',
            'purok_id' => $beneficiary->registered_purok_id,
            'inventory_movement_id' => $movementId,
            'distribution_date' => $data['distribution_date'],
            'location' => trim($data['location']),
            'notes' => $data['notes'] ?? null,
            'status' => 'completed',
            'created_at' => now(),
        ]);
        $this->auditLogger->write(
            $user,
            'create',
            'medicine_distribution_records',
            $id,
            null,
            ['beneficiary_id' => $beneficiary->id, 'item_id' => $lot->item_id, 'quantity' => $quantity],
            $request,
        );

        return $id;
    }

    private function reverseMedicineDistribution(
        object $record,
        array $definition,
        string $reason,
        User $user,
        Request $request,
    ): JsonResponse {
        $result = DB::transaction(function () use ($record, $definition, $reason, $user, $request): int|JsonResponse {
            $movement = DB::table('inventory_movements')->where('id', $record->inventory_movement_id)->first();
            if (! $movement || $movement->quantity_delta >= 0) {
                return ApiResponse::error('CONFLICT', 'The distribution stock movement cannot be reversed.', 409);
            }
            $lot = DB::table('inventory_lots')->where('id', $movement->lot_id)->lockForUpdate()->first();
            if (! $lot || $lot->status !== 'active') {
                return ApiResponse::error('CONFLICT', 'The stock lot is not available for a reversal.', 409);
            }

            $quantity = abs((float) $movement->quantity_delta);
            DB::table('inventory_lots')->where('id', $lot->id)->increment('on_hand_units', $quantity);
            $reversalMovementId = (int) DB::table('inventory_movements')->insertGetId([
                'item_id' => $movement->item_id,
                'lot_id' => $movement->lot_id,
                'movement_type' => 'adjustment_in',
                'quantity_delta' => $quantity,
                'moved_at' => now(),
                'reference_code' => 'REV-'.$record->id,
                'notes' => $reason,
                'created_by' => $user->id,
                'created_at' => now(),
            ]);
            DB::table($definition['table'])->where('id', $record->id)->update([
                'status' => 'reversed',
                'reversal_movement_id' => $reversalMovementId,
                'void_reason' => $reason,
                'reversed_at' => now(),
                'reversed_by' => $user->id,
            ]);
            $this->auditLogger->write(
                $user,
                'reverse',
                'medicine_distribution_records',
                (int) $record->id,
                ['status' => 'completed'],
                ['status' => 'reversed', 'reason' => $reason],
                $request,
            );

            return (int) $record->id;
        });
        if ($result instanceof JsonResponse) {
            return $result;
        }

        return ApiResponse::success($this->findRecord($result, $definition));
    }

    private function recordQuery(array $definition): Builder
    {
        $query = DB::table($definition['table'].' as e')
            ->join('community_service_beneficiaries as b', 'b.id', '=', 'e.beneficiary_id')
            ->join('patients as p', 'p.id', '=', 'b.patient_id')
            ->join('puroks as pk', 'pk.id', '=', 'e.purok_id')
            ->where('b.service_type', $definition['type'])
            ->whereNull('p.deleted_at')
            ->select([
                'e.*',
                'p.patient_code',
                'p.full_name as patient_name',
                'p.sex',
                'p.birth_date',
                'p.address',
                'pk.name as purok_name',
            ]);
        if ($definition['type'] === 'free_medicine') {
            $query->join('inventory_movements as im', 'im.id', '=', 'e.inventory_movement_id')
                ->join('inventory_lots as l', 'l.id', '=', 'im.lot_id')
                ->join('inventory_items as i', 'i.id', '=', 'im.item_id')
                ->addSelect([
                    'i.name as item_name',
                    'i.stock_unit',
                    'l.batch_code',
                    DB::raw('ABS(im.quantity_delta) as quantity'),
                ]);
        }

        return $query;
    }

    private function findBeneficiaryRow(int $id, array $definition): ?object
    {
        return DB::table('community_service_beneficiaries')
            ->where('id', $id)
            ->where('service_type', $definition['type'])
            ->first();
    }

    private function findBeneficiary(int $id, array $definition): ?array
    {
        $row = DB::table('community_service_beneficiaries as b')
            ->join('patients as p', 'p.id', '=', 'b.patient_id')
            ->join('puroks as pk', 'pk.id', '=', 'b.registered_purok_id')
            ->where('b.id', $id)
            ->where('b.service_type', $definition['type'])
            ->whereNull('p.deleted_at')
            ->first([
                'b.id',
                'b.service_type',
                'b.patient_id',
                'p.patient_code',
                'p.full_name as patient_name',
                'p.sex',
                'p.birth_date',
                'p.address',
                'b.registered_purok_id as purok_id',
                'pk.name as purok_name',
                'b.status',
                'b.registered_at',
            ]);

        return $row ? (array) $row : null;
    }

    private function writableBeneficiary(int $id, array $definition, User $user): \stdClass|JsonResponse
    {
        $beneficiary = $this->findBeneficiaryRow($id, $definition);
        if (! $beneficiary || $beneficiary->status !== 'active') {
            return ApiResponse::error('NOT_FOUND', 'An active service beneficiary is required.', 404);
        }
        if (! $this->purokAccess->contains($user, (int) $beneficiary->registered_purok_id)) {
            return ApiResponse::error('FORBIDDEN', 'You do not have access to this service beneficiary.', 403);
        }

        return $beneficiary;
    }

    private function findRecordRow(int $id, array $definition): ?object
    {
        return DB::table($definition['table'])->where('id', $id)->first();
    }

    private function findRecord(int $id, array $definition): ?array
    {
        $row = $this->recordQuery($definition)->where('e.id', $id)->first();

        return $row ? $this->presentRecord($row, $definition) : null;
    }

    private function presentRecord(object $row, array $definition): array
    {
        $result = (array) $row;
        $result['service_date'] = $row->{$definition['date']};
        if ($definition['type'] === 'blood_donation') {
            $result['volume_ml'] = $row->donated_ml;
            $result['age'] = null;
            if (! empty($row->birth_date)) {
                $birthDate = new \DateTimeImmutable((string) $row->birth_date);
                $donationDate = ! empty($row->donation_date)
                    ? new \DateTimeImmutable((string) $row->donation_date)
                    : new \DateTimeImmutable;
                $result['age'] = max(0, $birthDate->diff($donationDate)->y);
            }
        }

        return $result;
    }

    private function definition(string $service): array|JsonResponse
    {
        return self::SERVICES[$service]
            ?? ApiResponse::error('NOT_FOUND', 'Community health service not found.', 404);
    }

    private function actor(): User|JsonResponse
    {
        /** @var User|null $user */
        $user = auth()->guard('web')->user();
        if (! $user || $user->role === 'receiving') {
            return ApiResponse::error('FORBIDDEN', 'This account cannot access community health services.', 403);
        }

        return $user;
    }

    private function applyPurokFilter(
        Builder $query,
        mixed $purokId,
        User $user,
        string $column,
    ): ?JsonResponse {
        if ($purokId === null || $purokId === '') {
            return null;
        }
        if (! $this->purokAccess->contains($user, (int) $purokId)) {
            return ApiResponse::error('FORBIDDEN', 'You do not have access to this Purok.', 403);
        }
        $query->where($column, (int) $purokId);

        return null;
    }

    private function auditSnapshot(object $record): array
    {
        $snapshot = ['status' => $record->status ?? null];
        foreach (['service_date', 'donation_date', 'distribution_date', 'location', 'procedure_name', 'donated_ml', 'blood_group', 'method', 'quantity', 'notes'] as $field) {
            if (isset($record->{$field})) {
                $snapshot[$field] = $record->{$field};
            }
        }

        return $snapshot;
    }
}

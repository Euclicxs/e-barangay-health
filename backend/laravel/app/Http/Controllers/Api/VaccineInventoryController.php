<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\ApiResponse;
use App\Support\AuditLogger;
use App\Support\PurokAccess;
use App\Support\VaccineInventoryException;
use App\Support\VaccineInventoryService;
use App\Support\VaccineMonitoringCalculator;
use DateTimeImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class VaccineInventoryController extends Controller
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly PurokAccess $purokAccess,
        private readonly VaccineInventoryService $inventory,
        private readonly VaccineMonitoringCalculator $calculator,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $month = $this->resolveMonth($request->query('month'));
        if ($month instanceof JsonResponse) {
            return $month;
        }

        /** @var User $user */
        $user = auth()->guard('web')->user();

        return ApiResponse::success($this->monthlyReport($month, $user));
    }

    public function items(): JsonResponse
    {
        $items = DB::table('inventory_items')
            ->where('category', 'vaccine')
            ->orderBy('name')
            ->get([
                'id',
                'item_code',
                'name',
                'stock_unit',
                'package_unit',
                'units_per_package',
                'low_stock_threshold_units',
                'safety_stock_units',
                'wastage_allowance_pct',
                'requires_expiry',
                'status',
            ]);

        return ApiResponse::success($items);
    }

    public function rules(): JsonResponse
    {
        $rules = DB::table('vaccine_schedule_rules as r')
            ->join('inventory_items as i', 'i.id', '=', 'r.inventory_item_id')
            ->where('i.category', 'vaccine')
            ->orderBy('i.name')
            ->orderBy('r.dose_number')
            ->orderByDesc('r.effective_from')
            ->get([
                'r.id',
                'r.inventory_item_id',
                'r.dose_number',
                'r.minimum_age_days',
                'r.target_age_days',
                'r.interval_after_previous_days',
                'r.effective_from',
                'r.effective_to',
                'r.status',
                'i.item_code',
                'i.name as vaccine_name',
            ]);

        return ApiResponse::success($rules);
    }

    public function lots(): JsonResponse
    {
        $lots = DB::table('inventory_lots as l')
            ->join('inventory_items as i', 'i.id', '=', 'l.item_id')
            ->where('i.category', 'vaccine')
            ->where('i.status', 'active')
            ->where('l.status', 'active')
            ->where('l.on_hand_units', '>', 0)
            ->orderBy('i.name')
            ->orderBy('l.expiry_date')
            ->get([
                'l.id',
                'l.item_id',
                'l.batch_code',
                'l.received_date',
                'l.expiry_date',
                'l.packages_received',
                'l.units_per_package',
                'l.on_hand_units',
                'i.item_code',
                'i.name as vaccine_name',
                'i.package_unit',
            ]);

        return ApiResponse::success($lots);
    }

    public function storeItem(Request $request): JsonResponse
    {
        $validation = $this->validateItem($request, true);
        if ($validation instanceof JsonResponse) {
            return $validation;
        }
        /** @var User $user */
        $user = auth()->guard('web')->user();

        try {
            $id = (int) DB::table('inventory_items')->insertGetId([
                'item_code' => strtoupper(trim($request->string('item_code')->toString())),
                'category' => 'vaccine',
                'name' => trim($request->string('name')->toString()),
                'stock_unit' => 'dose',
                'package_unit' => 'vial',
                'units_per_package' => (int) $request->input('doses_per_vial'),
                'low_stock_threshold_units' => (int) $request->input('low_stock_threshold_doses', 0),
                'safety_stock_units' => (int) $request->input('safety_stock_doses', 0),
                'wastage_allowance_pct' => (float) $request->input('wastage_allowance_pct', 0),
                'requires_expiry' => true,
                'status' => 'active',
                'created_by' => $user->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            return ApiResponse::error('DUPLICATE', 'A vaccine with this code already exists.', 409);
        }
        $item = DB::table('inventory_items')->where('id', $id)->first();
        $this->auditLogger->write($user, 'create', 'inventory_items', $id, null, (array) $item, $request);

        return ApiResponse::success($item)->setStatusCode(201);
    }

    public function updateItem(Request $request, int $id): JsonResponse
    {
        $item = DB::table('inventory_items')->where('id', $id)->where('category', 'vaccine')->first();
        if (! $item) {
            return ApiResponse::error('NOT_FOUND', 'Vaccine inventory item not found.', 404);
        }
        $validation = $this->validateItem($request, false);
        if ($validation instanceof JsonResponse) {
            return $validation;
        }
        if ($request->input('status') === 'inactive'
            && DB::table('inventory_lots')->where('item_id', $id)->where('status', 'active')->where('on_hand_units', '>', 0)->exists()) {
            return ApiResponse::error('VACCINE_STOCK_REMAINS', 'Use or record the remaining vaccine doses before deactivating this item.', 409);
        }
        if ($request->input('status') === 'inactive'
            && DB::table('vaccine_schedule_rules')->where('inventory_item_id', $id)->where('status', 'active')->exists()) {
            return ApiResponse::error('VACCINE_SCHEDULE_ACTIVE', 'Deactivate the vaccine schedule rules before deactivating this item.', 409);
        }

        /** @var User $user */
        $user = auth()->guard('web')->user();
        $changes = [];
        foreach ([
            'name' => 'name',
            'doses_per_vial' => 'units_per_package',
            'low_stock_threshold_doses' => 'low_stock_threshold_units',
            'safety_stock_doses' => 'safety_stock_units',
            'wastage_allowance_pct' => 'wastage_allowance_pct',
            'status' => 'status',
        ] as $input => $column) {
            if ($request->exists($input)) {
                $changes[$column] = match ($input) {
                    'name' => trim((string) $request->input($input)),
                    'doses_per_vial', 'low_stock_threshold_doses', 'safety_stock_doses' => (int) $request->input($input),
                    'wastage_allowance_pct' => (float) $request->input($input),
                    default => $request->input($input),
                };
            }
        }
        if ($changes !== []) {
            $changes['updated_at'] = now();
            DB::table('inventory_items')->where('id', $id)->update($changes);
        }
        $updated = DB::table('inventory_items')->where('id', $id)->first();
        $this->auditLogger->write($user, 'update', 'inventory_items', $id, (array) $item, (array) $updated, $request);

        return ApiResponse::success($updated);
    }

    public function storeRule(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'inventory_item_id' => ['required', 'integer', 'min:1'],
            'dose_number' => ['required', 'integer', 'between:1,20'],
            'minimum_age_days' => ['required', 'integer', 'between:0,3650'],
            'target_age_days' => ['required', 'integer', 'between:0,3650'],
            'interval_after_previous_days' => ['nullable', 'integer', 'between:1,3650'],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'effective_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
        ]);
        if ($validator->fails()) {
            return ApiResponse::validation($validator->errors()->messages());
        }
        $data = $validator->validated();
        if ((int) $data['minimum_age_days'] > (int) $data['target_age_days']) {
            return ApiResponse::validation(['minimum_age_days' => ['Minimum age cannot exceed target age.']]);
        }
        if ((int) $data['dose_number'] > 1 && empty($data['interval_after_previous_days'])) {
            return ApiResponse::validation(['interval_after_previous_days' => ['A later dose requires an interval after the previous dose.']]);
        }
        if (! DB::table('inventory_items')->where('id', $data['inventory_item_id'])->where('category', 'vaccine')->where('status', 'active')->exists()) {
            return ApiResponse::validation(['inventory_item_id' => ['Select an active vaccine inventory item.']]);
        }

        /** @var User $user */
        $user = auth()->guard('web')->user();
        try {
            $id = DB::transaction(function () use ($data, $user): int|JsonResponse {
                $overlap = DB::table('vaccine_schedule_rules')
                    ->where('inventory_item_id', $data['inventory_item_id'])
                    ->where('dose_number', $data['dose_number'])
                    ->where('status', 'active')
                    ->where('effective_from', '<=', $data['effective_to'] ?? '9999-12-31')
                    ->where(function ($query) use ($data): void {
                        $query->whereNull('effective_to')
                            ->orWhere('effective_to', '>=', $data['effective_from']);
                    })
                    ->lockForUpdate()
                    ->exists();
                if ($overlap) {
                    return ApiResponse::error('SCHEDULE_OVERLAP', 'An active rule already covers this vaccine dose and effective period.', 409);
                }

                return (int) DB::table('vaccine_schedule_rules')->insertGetId([
                    'inventory_item_id' => $data['inventory_item_id'],
                    'dose_number' => $data['dose_number'],
                    'minimum_age_days' => $data['minimum_age_days'],
                    'target_age_days' => $data['target_age_days'],
                    'interval_after_previous_days' => $data['interval_after_previous_days'] ?? null,
                    'effective_from' => $data['effective_from'],
                    'effective_to' => $data['effective_to'] ?? null,
                    'status' => 'active',
                    'created_by' => $user->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            return ApiResponse::error('SCHEDULE_DUPLICATE', 'A schedule rule already exists for this dose and effective date.', 409);
        }
        if ($id instanceof JsonResponse) {
            return $id;
        }
        $rule = DB::table('vaccine_schedule_rules')->where('id', $id)->first();
        $this->auditLogger->write($user, 'create', 'vaccine_schedule_rules', $id, null, (array) $rule, $request);

        return ApiResponse::success($rule)->setStatusCode(201);
    }

    public function deactivateRule(Request $request, int $id): JsonResponse
    {
        $rule = DB::table('vaccine_schedule_rules')->where('id', $id)->first();
        if (! $rule) {
            return ApiResponse::error('NOT_FOUND', 'Vaccine schedule rule not found.', 404);
        }
        if ($rule->status === 'inactive') {
            return ApiResponse::success($rule);
        }

        /** @var User $user */
        $user = auth()->guard('web')->user();
        $effectiveTo = $rule->effective_to === null
            ? now()->toDateString()
            : min($rule->effective_to, now()->toDateString());
        DB::table('vaccine_schedule_rules')->where('id', $id)->update([
            'status' => 'inactive',
            'effective_to' => max($rule->effective_from, $effectiveTo),
            'updated_at' => now(),
        ]);
        $updated = DB::table('vaccine_schedule_rules')->where('id', $id)->first();
        $this->auditLogger->write($user, 'deactivate', 'vaccine_schedule_rules', $id, (array) $rule, (array) $updated, $request);

        return ApiResponse::success($updated);
    }

    public function receiveLot(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'item_id' => ['required', 'integer', 'min:1'],
            'batch_code' => ['required', 'string', 'max:100'],
            'received_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'expiry_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:received_date'],
            'vials_received' => ['required', 'integer', 'min:1', 'max:1000000'],
            'doses_per_vial' => ['required', 'integer', 'min:1', 'max:100000'],
        ]);
        if ($validator->fails()) {
            return ApiResponse::validation($validator->errors()->messages());
        }
        $data = $validator->validated();
        $item = DB::table('inventory_items')->where('id', $data['item_id'])->where('category', 'vaccine')->where('status', 'active')->first();
        if (! $item) {
            return ApiResponse::validation(['item_id' => ['Select an active vaccine inventory item.']]);
        }
        $dosesReceived = (int) $data['vials_received'] * (int) $data['doses_per_vial'];
        if ($dosesReceived > 1000000000) {
            return ApiResponse::validation(['vials_received' => ['The receipt quantity is too large.']]);
        }
        /** @var User $user */
        $user = auth()->guard('web')->user();

        try {
            $lotId = DB::transaction(function () use ($data, $dosesReceived, $user): int {
                $lotId = (int) DB::table('inventory_lots')->insertGetId([
                    'item_id' => $data['item_id'],
                    'batch_code' => trim($data['batch_code']),
                    'received_date' => $data['received_date'],
                    'expiry_date' => $data['expiry_date'],
                    'packages_received' => $data['vials_received'],
                    'units_per_package' => $data['doses_per_vial'],
                    'on_hand_units' => $dosesReceived,
                    'status' => 'active',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                DB::table('inventory_movements')->insert([
                    'item_id' => $data['item_id'],
                    'lot_id' => $lotId,
                    'movement_type' => 'received',
                    'quantity_delta' => $dosesReceived,
                    'package_quantity' => $data['vials_received'],
                    'moved_at' => $data['received_date'].' 08:00:00',
                    'reference_code' => trim($data['batch_code']),
                    'notes' => 'Vaccine stock receipt.',
                    'created_by' => $user->id,
                    'created_at' => now(),
                ]);

                return $lotId;
            });
        } catch (UniqueConstraintViolationException) {
            return ApiResponse::error('DUPLICATE_BATCH', 'This batch code already exists for the selected vaccine.', 409);
        }
        $lot = DB::table('inventory_lots')->where('id', $lotId)->first();
        $this->auditLogger->write(
            $user,
            'receive',
            'inventory_lots',
            $lotId,
            null,
            (array) $lot + ['doses_received' => $dosesReceived],
            $request,
        );

        return ApiResponse::success($lot)->setStatusCode(201);
    }

    public function recordLotMovement(Request $request, int $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'movement_type' => ['required', 'in:wasted,expired'],
            'quantity_doses' => ['required', 'integer', 'min:1', 'max:1000000000'],
            'moved_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);
        if ($validator->fails()) {
            return ApiResponse::validation($validator->errors()->messages());
        }
        $data = $validator->validated();
        /** @var User $user */
        $user = auth()->guard('web')->user();
        try {
            $movementId = DB::transaction(function () use ($data, $id, $user, $request): int|JsonResponse {
                $lot = DB::table('inventory_lots as l')
                    ->join('inventory_items as i', 'i.id', '=', 'l.item_id')
                    ->where('l.id', $id)
                    ->where('i.category', 'vaccine')
                    ->lockForUpdate()
                    ->first(['l.*', 'i.status as item_status', 'i.name as item_name']);
                if (! $lot) {
                    return ApiResponse::error('NOT_FOUND', 'Vaccine stock lot not found.', 404);
                }
                if ($lot->item_status !== 'active') {
                    return ApiResponse::error('VACCINE_UNAVAILABLE', 'This vaccine item is inactive.', 409);
                }
                if ((float) $data['quantity_doses'] > (float) $lot->on_hand_units) {
                    return ApiResponse::error('INSUFFICIENT_STOCK', 'The lot does not contain that many doses.', 409);
                }
                if ($data['movement_type'] === 'expired' && (empty($lot->expiry_date) || $lot->expiry_date > $data['moved_date'])) {
                    return ApiResponse::validation(['movement_type' => ['Expired doses can only be recorded on or after the lot expiry date.']]);
                }

                $remaining = (float) $lot->on_hand_units - (int) $data['quantity_doses'];
                DB::table('inventory_lots')->where('id', $id)->update([
                    'on_hand_units' => $remaining,
                    'status' => $remaining <= 0 ? 'exhausted' : $lot->status,
                    'updated_at' => now(),
                ]);
                $movementId = (int) DB::table('inventory_movements')->insertGetId([
                    'item_id' => $lot->item_id,
                    'lot_id' => $id,
                    'movement_type' => $data['movement_type'],
                    'quantity_delta' => -((int) $data['quantity_doses']),
                    'package_quantity' => null,
                    'immunization_record_id' => null,
                    'moved_at' => $data['moved_date'].' 16:00:00',
                    'reference_code' => null,
                    'notes' => $data['notes'] ?? null,
                    'created_by' => $user->id,
                    'created_at' => now(),
                ]);
                $this->auditLogger->write(
                    $user,
                    $data['movement_type'],
                    'inventory_movements',
                    $movementId,
                    ['lot_id' => $id, 'on_hand_units' => (float) $lot->on_hand_units],
                    ['quantity_delta' => -((int) $data['quantity_doses']), 'notes' => $data['notes'] ?? null],
                    $request,
                );

                return $movementId;
            });
        } catch (VaccineInventoryException $exception) {
            return ApiResponse::error($exception->errorCode, $exception->getMessage(), $exception->httpStatus);
        }
        if ($movementId instanceof JsonResponse) {
            return $movementId;
        }
        $movement = DB::table('inventory_movements')->where('id', $movementId)->first();

        return ApiResponse::success($movement)->setStatusCode(201);
    }

    public function administer(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'child_id' => ['required', 'integer', 'min:1'],
            'item_id' => ['required', 'integer', 'min:1'],
            'inventory_lot_id' => ['required', 'integer', 'min:1'],
            'dose' => ['required', 'integer', 'between:1,20'],
            'scheduled_date' => ['nullable', 'date_format:Y-m-d'],
            'administered_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);
        if ($validator->fails()) {
            return ApiResponse::validation($validator->errors()->messages());
        }
        $data = $validator->validated();
        /** @var User $user */
        $user = auth()->guard('web')->user();
        $child = DB::table('children as c')
            ->join('patients as p', 'p.id', '=', 'c.patient_id')
            ->where('c.id', $data['child_id'])
            ->whereNull('c.deleted_at')
            ->first(['c.id', 'c.purok_id', 'c.birth_date', 'p.full_name']);
        if (! $child) {
            return ApiResponse::error('NOT_FOUND', 'Child record not found.', 404);
        }
        if (! $this->purokAccess->contains($user, (int) $child->purok_id)) {
            return ApiResponse::error('FORBIDDEN', 'You do not have access to this child record.', 403);
        }
        $item = DB::table('inventory_items')->where('id', $data['item_id'])->where('category', 'vaccine')->where('status', 'active')->first();
        if (! $item) {
            return ApiResponse::error('NOT_FOUND', 'Active vaccine inventory item not found.', 404);
        }
        $code = strtoupper((string) $item->item_code);
        $scheduleError = $this->validateAdministrationSchedule(
            (int) $item->id,
            $child,
            $code,
            (int) $data['dose'],
            $data['administered_date'],
        );
        if ($scheduleError !== null) {
            return $scheduleError;
        }

        try {
            $recordId = DB::transaction(function () use ($data, $child, $code, $user, $request): int|JsonResponse {
                $record = DB::table('immunization_records')
                    ->where('child_id', $child->id)
                    ->whereRaw('UPPER(vaccine) = ?', [$code])
                    ->where('dose', $data['dose'])
                    ->lockForUpdate()
                    ->first();
                if ($record && ($record->status === 'administered' || $record->administered_date !== null)) {
                    return ApiResponse::error('ALREADY_ADMINISTERED', 'This vaccine dose is already marked administered.', 409);
                }
                $now = now();
                if ($record) {
                    DB::table('immunization_records')->where('id', $record->id)->update([
                        'scheduled_date' => $data['scheduled_date'] ?? $record->scheduled_date,
                        'administered_date' => $data['administered_date'],
                        'status' => 'administered',
                        'notes' => $data['notes'] ?? $record->notes,
                        'updated_at' => $now,
                    ]);
                    $recordId = (int) $record->id;
                } else {
                    $recordId = (int) DB::table('immunization_records')->insertGetId([
                        'child_id' => $child->id,
                        'vaccine' => $code,
                        'dose' => $data['dose'],
                        'scheduled_date' => $data['scheduled_date'] ?? null,
                        'administered_date' => $data['administered_date'],
                        'status' => 'administered',
                        'notes' => $data['notes'] ?? null,
                        'created_by' => $user->id,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
                $this->inventory->consumeDose(
                    $recordId,
                    $code,
                    (int) $data['inventory_lot_id'],
                    $data['administered_date'],
                    $user,
                    $request,
                );
                $this->auditLogger->write(
                    $user,
                    'administer',
                    'immunization_records',
                    $recordId,
                    $record ? (array) $record : null,
                    [
                        'child_id' => (int) $child->id,
                        'vaccine' => $code,
                        'dose' => (int) $data['dose'],
                        'inventory_lot_id' => (int) $data['inventory_lot_id'],
                        'administered_date' => $data['administered_date'],
                    ],
                    $request,
                );

                return $recordId;
            });
        } catch (VaccineInventoryException $exception) {
            return ApiResponse::error($exception->errorCode, $exception->getMessage(), $exception->httpStatus);
        } catch (UniqueConstraintViolationException) {
            return ApiResponse::error('DUPLICATE', 'This child already has a record for this vaccine dose.', 409);
        }
        if ($recordId instanceof JsonResponse) {
            return $recordId;
        }
        $record = DB::table('immunization_records')->where('id', $recordId)->first();

        return ApiResponse::success($record)->setStatusCode(201);
    }

    public function reportCsv(Request $request)
    {
        $month = $this->resolveMonth($request->query('month'));
        if ($month instanceof JsonResponse) {
            return $month;
        }
        /** @var User $user */
        $user = auth()->guard('web')->user();
        $report = $this->monthlyReport($month, $user);
        $stream = fopen('php://temp', 'r+');
        fputcsv($stream, [
            'Month',
            'Vaccine code',
            'Vaccine',
            'Schedule configured',
            'Eligible children',
            'Scheduled children',
            'Vaccinated children',
            'Remaining children',
            'Remaining dose requirements',
            'Doses received',
            'Vials received',
            'Doses administered',
            'Doses wasted',
            'Doses expired',
            'Usable doses now',
            'Projected additional doses',
            'Estimated vials to order',
            'Untracked administered doses',
        ]);
        foreach ($report['vaccines'] as $row) {
            fputcsv($stream, [
                $month,
                $row['vaccine_code'],
                $row['vaccine_name'],
                $row['schedule_configured'] ? 'yes' : 'no',
                $row['eligible_children'],
                $row['scheduled_children'],
                $row['vaccinated_children'],
                $row['remaining_children'],
                $row['remaining_dose_requirements'],
                $row['doses_received'],
                $row['vials_received'],
                $row['doses_administered'],
                $row['doses_wasted'],
                $row['doses_expired'],
                $row['usable_doses_now'],
                $row['projected_additional_doses'],
                $row['estimated_vials_to_order'] ?? '',
                $row['untracked_administered_doses'],
            ]);
        }
        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="vaccine-report-'.$month.'.csv"',
        ]);
    }

    private function monthlyReport(string $month, User $user): array
    {
        $start = new DateTimeImmutable($month.'-01');
        $end = $start->modify('last day of this month')->format('Y-m-d');
        $purokIds = $this->purokAccess->idsFor($user);
        $children = $purokIds === [] ? [] : DB::table('children')
            ->whereIn('purok_id', $purokIds)
            ->whereNull('deleted_at')
            ->get(['id', 'birth_date'])
            ->map(static fn (object $row): array => (array) $row)
            ->all();
        $childIds = array_column($children, 'id');
        $records = $childIds === [] ? [] : DB::table('immunization_records')
            ->whereIn('child_id', $childIds)
            ->get(['id', 'child_id', 'vaccine', 'dose', 'scheduled_date', 'administered_date', 'status'])
            ->map(static fn (object $row): array => (array) $row)
            ->all();
        $items = DB::table('inventory_items')
            ->where('category', 'vaccine')
            ->get([
                'id',
                'item_code',
                'name',
                'units_per_package',
                'low_stock_threshold_units',
                'safety_stock_units',
                'wastage_allowance_pct',
                'status',
            ])
            ->map(static function (object $row): array {
                $item = (array) $row;
                $item['configured'] = true;

                return $item;
            })
            ->all();
        $itemIds = array_column($items, 'id');
        $rules = [];
        $lots = [];
        $movements = [];
        if ($itemIds !== []) {
            foreach (DB::table('vaccine_schedule_rules')
                ->whereIn('inventory_item_id', $itemIds)
                ->where('effective_from', '<=', $end)
                ->where(function ($query) use ($start): void {
                    $query->whereNull('effective_to')->orWhere('effective_to', '>=', $start->format('Y-m-d'));
                })
                ->get()
                ->all() as $rule) {
                $rules[(int) $rule->inventory_item_id][] = (array) $rule;
            }
            $lots = DB::table('inventory_lots')
                ->whereIn('item_id', $itemIds)
                ->get(['item_id', 'status', 'expiry_date', 'on_hand_units'])
                ->map(static fn (object $row): array => (array) $row)
                ->all();
            $movements = DB::table('inventory_movements')
                ->whereIn('item_id', $itemIds)
                ->whereBetween('moved_at', [$start->format('Y-m-d').' 00:00:00', $end.' 23:59:59'])
                ->get(['id', 'item_id', 'movement_type', 'quantity_delta', 'package_quantity', 'immunization_record_id'])
                ->map(static fn (object $row): array => (array) $row)
                ->all();
        }

        return $this->calculator->calculate(
            $month,
            $items,
            $rules,
            $children,
            $records,
            $movements,
            $lots,
            now()->toDateString(),
        );
    }

    private function validateAdministrationSchedule(
        int $itemId,
        object $child,
        string $vaccineCode,
        int $dose,
        string $administeredDate,
    ): ?JsonResponse {
        $rule = DB::table('vaccine_schedule_rules')
            ->where('inventory_item_id', $itemId)
            ->where('dose_number', $dose)
            ->where('status', 'active')
            ->where('effective_from', '<=', $administeredDate)
            ->where(function ($query) use ($administeredDate): void {
                $query->whereNull('effective_to')->orWhere('effective_to', '>=', $administeredDate);
            })
            ->first();
        if (! $rule) {
            return ApiResponse::error('SCHEDULE_NOT_CONFIGURED', 'No active system schedule rule covers this vaccine dose and date.', 422);
        }
        if (empty($child->birth_date)) {
            return ApiResponse::validation(['child_id' => ['A child birth date is required to validate the configured vaccine schedule.']]);
        }
        $birthDate = new DateTimeImmutable((string) $child->birth_date);
        $adminDate = new DateTimeImmutable($administeredDate);
        if ($adminDate < $birthDate
            || (int) $birthDate->diff($adminDate)->format('%a') < (int) $rule->minimum_age_days) {
            return ApiResponse::error('MINIMUM_AGE_NOT_MET', 'The child has not reached the configured minimum age for this dose.', 422);
        }
        if ($dose > 1) {
            $previousDoses = DB::table('immunization_records')
                ->where('child_id', $child->id)
                ->whereRaw('UPPER(vaccine) = ?', [$vaccineCode])
                ->whereBetween('dose', [1, $dose - 1])
                ->where('status', 'administered')
                ->whereNotNull('administered_date')
                ->where('administered_date', '<=', $administeredDate)
                ->get(['dose', 'administered_date'])
                ->keyBy('dose');
            for ($previousDose = 1; $previousDose < $dose; $previousDose++) {
                if (! $previousDoses->has($previousDose)) {
                    return ApiResponse::error('PREVIOUS_DOSE_REQUIRED', 'All previous doses must be administered before this dose.', 422);
                }
            }
            $previous = $previousDoses->get($dose - 1);
            $interval = (int) ($rule->interval_after_previous_days ?? 0);
            if (! $previous || $interval < 1) {
                return ApiResponse::error('PREVIOUS_DOSE_REQUIRED', 'A previous administered dose and configured interval are required for this dose number.', 422);
            }
            $nextAllowed = (new DateTimeImmutable((string) $previous->administered_date))
                ->modify('+'.$interval.' days');
            if ($adminDate < $nextAllowed) {
                return ApiResponse::error('DOSE_INTERVAL_NOT_MET', 'The configured interval after the previous dose has not elapsed.', 422);
            }
        }

        return null;
    }

    private function resolveMonth(mixed $value): string|JsonResponse
    {
        if ($value === null) {
            return now()->format('Y-m');
        }
        if (! is_string($value) || ! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $value)) {
            return ApiResponse::validation(['month' => ['Select a valid month in YYYY-MM format.']]);
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value.'-01');
        if (! $date) {
            return ApiResponse::validation(['month' => ['Select a valid month in YYYY-MM format.']]);
        }

        return $value;
    }

    private function validateItem(Request $request, bool $creating): ?JsonResponse
    {
        $rules = [
            'item_code' => ['sometimes', 'required', 'regex:/^[A-Za-z0-9_-]{1,64}$/'],
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:191'],
            'doses_per_vial' => [$creating ? 'required' : 'sometimes', 'integer', 'between:1,100000'],
            'low_stock_threshold_doses' => ['sometimes', 'integer', 'between:0,1000000000'],
            'safety_stock_doses' => ['sometimes', 'integer', 'between:0,1000000000'],
            'wastage_allowance_pct' => ['sometimes', 'numeric', 'between:0,99.99'],
            'status' => ['sometimes', 'in:active,inactive'],
        ];
        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            return ApiResponse::validation($validator->errors()->messages());
        }
        if (! $creating && $request->exists('item_code')) {
            return ApiResponse::validation(['item_code' => ['Vaccine codes cannot be changed after creation.']]);
        }
        if ($request->exists('wastage_allowance_pct') && (float) $request->input('wastage_allowance_pct') >= 100) {
            return ApiResponse::validation(['wastage_allowance_pct' => ['Wastage allowance must be less than 100 percent.']]);
        }

        return null;
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\ApiResponse;
use App\Support\AuditLogger;
use App\Support\PurokAccess;
use App\Support\SupplyForecastCalculator;
use DateTimeImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

class SupplyInventoryController extends Controller
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly PurokAccess $purokAccess,
        private readonly SupplyForecastCalculator $calculator,
    ) {}

    public function forecast(Request $request): JsonResponse
    {
        $actor = $this->actor();
        if ($actor instanceof JsonResponse) {
            return $actor;
        }

        $validator = Validator::make($request->query(), [
            'month' => ['sometimes', 'regex:/^\d{4}-\d{2}$/'],
            'category' => ['sometimes', 'in:all,medicine,vaccine'],
            'lookback_days' => ['sometimes', 'integer', 'min:7', 'max:365'],
            'q' => ['sometimes', 'string', 'max:191'],
            'include_inactive' => ['sometimes', 'boolean'],
        ]);
        if ($validator->fails()) {
            return ApiResponse::validation($validator->errors()->messages());
        }

        $month = (string) ($request->query('month') ?: now()->format('Y-m'));
        $parsedMonth = DateTimeImmutable::createFromFormat('!Y-m', $month);
        if (! $parsedMonth || $parsedMonth->format('Y-m') !== $month) {
            return ApiResponse::validation(['month' => ['Month must use YYYY-MM format.']]);
        }

        $category = (string) ($request->query('category') ?: 'all');
        $lookbackDays = (int) ($request->query('lookback_days') ?: 90);
        $includeInactive = filter_var($request->query('include_inactive', false), FILTER_VALIDATE_BOOLEAN);
        $search = trim((string) ($request->query('q') ?? ''));

        $itemsQuery = DB::table('inventory_items')
            ->whereIn('category', $category === 'all' ? ['medicine', 'vaccine'] : [$category]);
        if (! $includeInactive) {
            $itemsQuery->where('status', 'active');
        }
        if ($search !== '') {
            $like = '%'.$search.'%';
            $itemsQuery->where(function ($query) use ($like): void {
                $query->where('name', 'like', $like)->orWhere('item_code', 'like', $like);
            });
        }
        $items = $itemsQuery->orderBy('name')->get()->map(static fn (object $row): array => (array) $row)->all();

        $itemIds = array_column($items, 'id');
        $lots = $itemIds === []
            ? []
            : DB::table('inventory_lots')->whereIn('item_id', $itemIds)->get()
                ->map(static fn (object $row): array => (array) $row)->all();
        $movements = $itemIds === []
            ? []
            : DB::table('inventory_movements')->whereIn('item_id', $itemIds)->get()
                ->map(static fn (object $row): array => (array) $row)->all();

        $rules = [];
        $children = [];
        $immunizationRecords = [];
        $hasVaccineItems = array_filter($items, static fn (array $item): bool => ($item['category'] ?? '') === 'vaccine') !== [];
        if ($hasVaccineItems && Schema::hasTable('vaccine_schedule_rules')) {
            foreach (DB::table('vaccine_schedule_rules')->where('status', 'active')->get() as $rule) {
                $rules[(int) $rule->inventory_item_id][] = (array) $rule;
            }
            if ($rules !== [] && Schema::hasTable('children') && Schema::hasTable('immunization_records')) {
                $childrenQuery = DB::table('children')->whereNull('deleted_at');
                $this->purokAccess->scopeQuery($childrenQuery, $actor);
                $children = $childrenQuery->get(['id', 'purok_id', 'birth_date'])
                    ->map(static fn (object $row): array => (array) $row)->all();
                $childIds = array_column($children, 'id');
                $immunizationRecords = $childIds === []
                    ? []
                    : DB::table('immunization_records')
                        ->whereIn('child_id', $childIds)
                        ->get(['id', 'child_id', 'vaccine', 'dose', 'scheduled_date', 'administered_date', 'status'])
                        ->map(static fn (object $row): array => (array) $row)->all();
            }
        }

        return ApiResponse::success($this->calculator->calculate(
            $month,
            $items,
            $lots,
            $movements,
            $rules,
            $children,
            $immunizationRecords,
            now()->toDateString(),
            $lookbackDays,
        ));
    }

    public function items(Request $request): JsonResponse
    {
        $actor = $this->actor();
        if ($actor instanceof JsonResponse) {
            return $actor;
        }

        $validator = Validator::make($request->query(), [
            'category' => ['sometimes', 'in:all,medicine,vaccine'],
            'q' => ['sometimes', 'string', 'max:191'],
        ]);
        if ($validator->fails()) {
            return ApiResponse::validation($validator->errors()->messages());
        }

        $category = (string) ($request->query('category') ?: 'all');
        $query = DB::table('inventory_items')
            ->whereIn('category', $category === 'all' ? ['medicine', 'vaccine'] : [$category]);

        $search = trim((string) ($request->query('q') ?? ''));
        if ($search !== '') {
            $like = '%'.$search.'%';
            $query->where(function ($sub) use ($like): void {
                $sub->where('name', 'like', $like)->orWhere('item_code', 'like', $like);
            });
        }

        $items = $query->orderBy('name')->get([
            'id', 'item_code', 'category', 'name', 'stock_unit', 'package_unit',
            'units_per_package', 'low_stock_threshold_units', 'safety_stock_units',
            'wastage_allowance_pct', 'requires_expiry', 'status',
        ]);

        return ApiResponse::success($items->map(static fn (object $row): array => (array) $row)->all());
    }

    public function storeItem(Request $request): JsonResponse
    {
        $actor = $this->actor();
        if ($actor instanceof JsonResponse) {
            return $actor;
        }

        $validator = Validator::make($request->all(), [
            'category' => ['required', 'in:medicine,vaccine'],
            'item_code' => ['required', 'string', 'max:64'],
            'name' => ['required', 'string', 'max:191'],
            'stock_unit' => ['required', 'string', 'max:32'],
            'package_unit' => ['required', 'string', 'max:32'],
            'units_per_package' => ['required', 'numeric', 'gt:0', 'max:100000'],
            'low_stock_threshold_units' => ['sometimes', 'numeric', 'min:0', 'max:1000000'],
            'safety_stock_units' => ['sometimes', 'numeric', 'min:0', 'max:1000000'],
            'wastage_allowance_pct' => ['sometimes', 'numeric', 'min:0', 'lt:100'],
            'requires_expiry' => ['sometimes', 'boolean'],
            'status' => ['sometimes', 'in:active,inactive'],
        ]);
        if ($validator->fails()) {
            return ApiResponse::validation($validator->errors()->messages());
        }

        $data = $validator->validated();
        $code = strtoupper(trim($data['item_code']));
        if (DB::table('inventory_items')->whereRaw('UPPER(item_code) = ?', [$code])->exists()) {
            return ApiResponse::error('CONFLICT', 'This item code is already registered.', 409);
        }

        try {
            $id = (int) DB::table('inventory_items')->insertGetId([
                'item_code' => $code,
                'category' => $data['category'],
                'name' => trim($data['name']),
                'stock_unit' => trim($data['stock_unit']),
                'package_unit' => trim($data['package_unit']),
                'units_per_package' => (float) $data['units_per_package'],
                'low_stock_threshold_units' => (float) ($data['low_stock_threshold_units'] ?? 0),
                'safety_stock_units' => (float) ($data['safety_stock_units'] ?? 0),
                'wastage_allowance_pct' => (float) ($data['wastage_allowance_pct'] ?? 0),
                'requires_expiry' => array_key_exists('requires_expiry', $data) ? (bool) $data['requires_expiry'] : true,
                'status' => $data['status'] ?? 'active',
                'created_by' => $actor->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            return ApiResponse::error('CONFLICT', 'This item code is already registered.', 409);
        }

        $item = DB::table('inventory_items')->where('id', $id)->first();
        $this->auditLogger->write($actor, 'create', 'inventory_items', $id, null, (array) $item, $request);

        return ApiResponse::created((array) $item);
    }

    public function updateItem(Request $request, int $id): JsonResponse
    {
        $actor = $this->actor();
        if ($actor instanceof JsonResponse) {
            return $actor;
        }

        $existing = DB::table('inventory_items')
            ->where('id', $id)
            ->whereIn('category', ['medicine', 'vaccine'])
            ->first();
        if (! $existing) {
            return ApiResponse::notFound('Inventory item not found.');
        }

        $validator = Validator::make($request->all(), [
            'category' => ['sometimes', 'in:medicine,vaccine'],
            'name' => ['sometimes', 'string', 'max:191'],
            'stock_unit' => ['sometimes', 'string', 'max:32'],
            'package_unit' => ['sometimes', 'string', 'max:32'],
            'units_per_package' => ['sometimes', 'numeric', 'gt:0', 'max:100000'],
            'low_stock_threshold_units' => ['sometimes', 'numeric', 'min:0', 'max:1000000'],
            'safety_stock_units' => ['sometimes', 'numeric', 'min:0', 'max:1000000'],
            'wastage_allowance_pct' => ['sometimes', 'numeric', 'min:0', 'lt:100'],
            'requires_expiry' => ['sometimes', 'boolean'],
            'status' => ['sometimes', 'in:active,inactive'],
        ]);
        if ($validator->fails()) {
            return ApiResponse::validation($validator->errors()->messages());
        }

        $data = $validator->validated();
        $changes = [];
        foreach ([
            'category', 'name', 'stock_unit', 'package_unit', 'units_per_package',
            'low_stock_threshold_units', 'safety_stock_units', 'wastage_allowance_pct',
            'requires_expiry', 'status',
        ] as $field) {
            if (array_key_exists($field, $data)) {
                $changes[$field] = is_string($data[$field]) ? trim($data[$field]) : $data[$field];
            }
        }
        if ($changes === []) {
            return ApiResponse::validation(['fields' => ['No updatable fields were supplied.']]);
        }

        $changes['updated_at'] = now();
        DB::table('inventory_items')->where('id', $id)->update($changes);
        $updated = DB::table('inventory_items')->where('id', $id)->first();
        $this->auditLogger->write($actor, 'update', 'inventory_items', $id, (array) $existing, (array) $updated, $request);

        return ApiResponse::success((array) $updated);
    }

    public function receiveLot(Request $request): JsonResponse
    {
        $actor = $this->actor();
        if ($actor instanceof JsonResponse) {
            return $actor;
        }

        $validator = Validator::make($request->all(), [
            'item_id' => ['required', 'integer', 'min:1'],
            'batch_code' => ['required', 'string', 'max:100'],
            'received_date' => ['required', 'date_format:Y-m-d'],
            'expiry_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:received_date'],
            'packages_received' => ['required', 'numeric', 'gt:0', 'max:100000'],
            'units_per_package' => ['sometimes', 'numeric', 'gt:0', 'max:100000'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);
        if ($validator->fails()) {
            return ApiResponse::validation($validator->errors()->messages());
        }

        $data = $validator->validated();
        $item = DB::table('inventory_items')
            ->where('id', $data['item_id'])
            ->whereIn('category', ['medicine', 'vaccine'])
            ->first();
        if (! $item) {
            return ApiResponse::validation(['item_id' => ['Selected medicine or vaccine item was not found.']]);
        }
        if ($item->requires_expiry && empty($data['expiry_date'])) {
            return ApiResponse::validation(['expiry_date' => ['Expiry date is required for this item.']]);
        }

        $batchCode = trim($data['batch_code']);
        if (DB::table('inventory_lots')->where('item_id', $item->id)->where('batch_code', $batchCode)->exists()) {
            return ApiResponse::error('DUPLICATE_BATCH', 'This batch code already exists for the selected item.', 409);
        }

        $unitsPerPackage = (float) ($data['units_per_package'] ?? $item->units_per_package);
        $packages = (float) $data['packages_received'];
        $receivedUnits = round($packages * $unitsPerPackage, 3);

        try {
            $lotId = DB::transaction(function () use ($item, $batchCode, $data, $packages, $unitsPerPackage, $receivedUnits, $actor, $request): int {
                $id = (int) DB::table('inventory_lots')->insertGetId([
                    'item_id' => $item->id,
                    'batch_code' => $batchCode,
                    'received_date' => $data['received_date'],
                    'expiry_date' => $data['expiry_date'] ?? null,
                    'packages_received' => $packages,
                    'units_per_package' => $unitsPerPackage,
                    'on_hand_units' => $receivedUnits,
                    'status' => 'active',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $movementId = (int) DB::table('inventory_movements')->insertGetId([
                    'item_id' => $item->id,
                    'lot_id' => $id,
                    'movement_type' => 'received',
                    'quantity_delta' => $receivedUnits,
                    'package_quantity' => $packages,
                    'moved_at' => $data['received_date'].' 08:00:00',
                    'reference_code' => 'RCV-'.$id,
                    'notes' => isset($data['notes']) && trim((string) $data['notes']) !== ''
                        ? trim((string) $data['notes'])
                        : 'Stock lot received into inventory.',
                    'created_by' => $actor->id,
                    'created_at' => now(),
                ]);

                $this->auditLogger->write($actor, 'receive_lot', 'inventory_lots', $id, null, [
                    'item_id' => $item->id,
                    'batch_code' => $batchCode,
                    'on_hand_units' => $receivedUnits,
                    'movement_id' => $movementId,
                ], $request);

                return $id;
            });
        } catch (UniqueConstraintViolationException) {
            return ApiResponse::error('DUPLICATE_BATCH', 'This batch code already exists for the selected item.', 409);
        }

        $lot = DB::table('inventory_lots as l')
            ->join('inventory_items as i', 'i.id', '=', 'l.item_id')
            ->where('l.id', $lotId)
            ->first([
                'l.*',
                'i.item_code',
                'i.name as item_name',
                'i.category',
                'i.stock_unit',
                'i.package_unit',
            ]);

        return ApiResponse::created((array) $lot);
    }

    public function movements(Request $request): JsonResponse
    {
        $actor = $this->actor();
        if ($actor instanceof JsonResponse) {
            return $actor;
        }

        $validator = Validator::make($request->query(), [
            'category' => ['sometimes', 'in:all,medicine,vaccine'],
            'movement_type' => ['sometimes', 'in:received,distributed,administered,wasted,expired,adjustment_in,adjustment_out'],
            'q' => ['sometimes', 'string', 'max:191'],
            'start_date' => ['sometimes', 'date_format:Y-m-d'],
            'end_date' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        if ($validator->fails()) {
            return ApiResponse::validation($validator->errors()->messages());
        }

        $category = (string) ($request->query('category') ?: 'all');
        $query = DB::table('inventory_movements as m')
            ->join('inventory_items as i', 'i.id', '=', 'm.item_id')
            ->join('inventory_lots as l', 'l.id', '=', 'm.lot_id')
            ->whereIn('i.category', $category === 'all' ? ['medicine', 'vaccine'] : [$category]);

        if ($request->filled('movement_type')) {
            $query->where('m.movement_type', $request->query('movement_type'));
        }
        if ($request->filled('start_date')) {
            $query->whereDate('m.moved_at', '>=', $request->query('start_date'));
        }
        if ($request->filled('end_date')) {
            $query->whereDate('m.moved_at', '<=', $request->query('end_date'));
        }
        $search = trim((string) ($request->query('q') ?? ''));
        if ($search !== '') {
            $like = '%'.$search.'%';
            $query->where(function ($sub) use ($like): void {
                $sub->where('i.name', 'like', $like)
                    ->orWhere('i.item_code', 'like', $like)
                    ->orWhere('l.batch_code', 'like', $like)
                    ->orWhere('m.notes', 'like', $like)
                    ->orWhere('m.reference_code', 'like', $like);
            });
        }

        $page = max(1, (int) ($request->query('page') ?: 1));
        $perPage = min(100, max(1, (int) ($request->query('per_page') ?: 10)));
        $total = (clone $query)->count('m.id');

        $rows = (clone $query)
            ->orderByDesc('m.moved_at')
            ->orderByDesc('m.id')
            ->forPage($page, $perPage)
            ->get([
                'm.id',
                'm.item_id',
                'm.lot_id',
                'm.movement_type',
                'm.quantity_delta',
                'm.moved_at',
                'm.reference_code',
                'm.notes',
                'i.item_code',
                'i.name as item_name',
                'i.category',
                'i.stock_unit',
                'l.batch_code',
            ]);

        $revRefs = [];
        if ($rows->isNotEmpty()) {
            $refs = $rows->map(static fn (object $row): string => 'REV-'.$row->id)->all();
            $revRefs = DB::table('inventory_movements')
                ->whereIn('reference_code', $refs)
                ->pluck('reference_code')
                ->flip()
                ->all();
        }

        $data = $rows->map(static function (object $row) use ($revRefs): array {
            $item = (array) $row;
            $ref = (string) ($row->reference_code ?? '');
            $item['quantity'] = abs((float) $row->quantity_delta);
            $item['moved_date'] = substr((string) $row->moved_at, 0, 10);
            $item['is_reversal'] = str_starts_with($ref, 'REV-');
            $item['is_reversed'] = isset($revRefs['REV-'.$row->id]);

            return $item;
        })->all();

        return ApiResponse::success($data, 200, [
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
        ]);
    }

    public function storeMovement(Request $request): JsonResponse
    {
        $actor = $this->actor();
        if ($actor instanceof JsonResponse) {
            return $actor;
        }

        $validator = Validator::make($request->all(), [
            'inventory_lot_id' => ['required', 'integer', 'min:1'],
            'movement_type' => ['required', 'in:distributed,administered,wasted,expired,adjustment_in,adjustment_out'],
            'quantity' => ['required', 'numeric', 'gt:0', 'max:100000'],
            'moved_date' => ['required', 'date_format:Y-m-d'],
            'reference_code' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);
        if ($validator->fails()) {
            return ApiResponse::validation($validator->errors()->messages());
        }

        $data = $validator->validated();
        $quantity = round((float) $data['quantity'], 3);
        $type = (string) $data['movement_type'];
        $isInbound = $type === 'adjustment_in';

        $result = DB::transaction(function () use ($data, $quantity, $type, $isInbound, $actor, $request): array|JsonResponse {
            $lot = DB::table('inventory_lots as l')
                ->join('inventory_items as i', 'i.id', '=', 'l.item_id')
                ->where('l.id', $data['inventory_lot_id'])
                ->whereIn('i.category', ['medicine', 'vaccine'])
                ->lockForUpdate()
                ->first([
                    'l.*',
                    'i.item_code',
                    'i.name as item_name',
                    'i.category',
                    'i.stock_unit',
                    'i.status as item_status',
                ]);

            if (! $lot) {
                return ApiResponse::validation(['inventory_lot_id' => ['Selected medicine or vaccine lot was not found.']]);
            }
            if ($lot->item_status !== 'active' || $lot->status !== 'active') {
                return ApiResponse::error('LOT_UNAVAILABLE', 'Selected lot or item is not active.', 409);
            }
            if (in_array($type, ['distributed', 'administered'], true)
                && $lot->expiry_date !== null
                && ($lot->expiry_date < now()->toDateString() || $data['moved_date'] > $lot->expiry_date)) {
                return ApiResponse::validation(['inventory_lot_id' => ['Expired stock cannot be distributed or administered.']]);
            }

            if (! $isInbound && (float) $lot->on_hand_units < $quantity) {
                return ApiResponse::error('INSUFFICIENT_STOCK', 'Stock on hand is insufficient for this quantity.', 409);
            }

            $delta = $isInbound ? $quantity : -$quantity;
            $newOnHand = round((float) $lot->on_hand_units + $delta, 3);

            DB::table('inventory_lots')->where('id', $lot->id)->update([
                'on_hand_units' => $newOnHand,
                'status' => $newOnHand <= 0 ? 'exhausted' : 'active',
                'updated_at' => now(),
            ]);

            $movementId = (int) DB::table('inventory_movements')->insertGetId([
                'item_id' => $lot->item_id,
                'lot_id' => $lot->id,
                'movement_type' => $type,
                'quantity_delta' => $delta,
                'package_quantity' => null,
                'moved_at' => $data['moved_date'].' 12:00:00',
                'reference_code' => isset($data['reference_code']) && trim((string) $data['reference_code']) !== ''
                    ? trim((string) $data['reference_code'])
                    : null,
                'notes' => isset($data['notes']) && trim((string) $data['notes']) !== ''
                    ? trim((string) $data['notes'])
                    : null,
                'created_by' => $actor->id,
                'created_at' => now(),
            ]);

            $this->auditLogger->write($actor, $type, 'inventory_movements', $movementId, [
                'lot_id' => $lot->id,
                'on_hand_units' => (float) $lot->on_hand_units,
            ], [
                'movement_type' => $type,
                'quantity_delta' => $delta,
                'on_hand_units' => $newOnHand,
            ], $request);

            return [
                'id' => $movementId,
                'item_id' => (int) $lot->item_id,
                'lot_id' => (int) $lot->id,
                'item_code' => $lot->item_code,
                'item_name' => $lot->item_name,
                'category' => $lot->category,
                'stock_unit' => $lot->stock_unit,
                'batch_code' => $lot->batch_code,
                'movement_type' => $type,
                'quantity' => $quantity,
                'moved_date' => $data['moved_date'],
                'on_hand_units' => $newOnHand,
            ];
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return ApiResponse::created($result);
    }

    public function reverseMovement(Request $request, int $id): JsonResponse
    {
        $actor = $this->actor();
        if ($actor instanceof JsonResponse) {
            return $actor;
        }

        $validator = Validator::make($request->all(), [
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);
        if ($validator->fails()) {
            return ApiResponse::validation($validator->errors()->messages());
        }

        $reason = trim((string) $validator->validated()['reason']);
        $revCode = 'REV-'.$id;

        $result = DB::transaction(function () use ($id, $reason, $revCode, $actor, $request): array|JsonResponse {
            $movement = DB::table('inventory_movements as m')
                ->join('inventory_items as i', 'i.id', '=', 'm.item_id')
                ->where('m.id', $id)
                ->whereIn('i.category', ['medicine', 'vaccine'])
                ->lockForUpdate()
                ->first(['m.*', 'i.name as item_name', 'i.stock_unit']);

            if (! $movement) {
                return ApiResponse::notFound('Inventory movement not found.');
            }
            if (str_starts_with((string) ($movement->reference_code ?? ''), 'REV-')) {
                return ApiResponse::error('CONFLICT', 'A reversal entry cannot be reversed.', 409);
            }
            if (DB::table('inventory_movements')->where('reference_code', $revCode)->exists()) {
                return ApiResponse::error('CONFLICT', 'This movement has already been reversed.', 409);
            }

            $lot = DB::table('inventory_lots')->where('id', $movement->lot_id)->lockForUpdate()->first();
            if (! $lot) {
                return ApiResponse::error('INVENTORY_INTEGRITY_ERROR', 'Associated stock lot was not found.', 409);
            }

            $counterDelta = -(float) $movement->quantity_delta;
            $newOnHand = round((float) $lot->on_hand_units + $counterDelta, 3);
            if ($newOnHand < 0) {
                return ApiResponse::error('INSUFFICIENT_STOCK', 'Cannot reverse this receipt because stock from this lot has already been consumed.', 409);
            }

            DB::table('inventory_lots')->where('id', $lot->id)->update([
                'on_hand_units' => $newOnHand,
                'status' => $newOnHand <= 0 ? 'exhausted' : ($lot->status === 'exhausted' ? 'active' : $lot->status),
                'updated_at' => now(),
            ]);

            $reversalId = (int) DB::table('inventory_movements')->insertGetId([
                'item_id' => $movement->item_id,
                'lot_id' => $movement->lot_id,
                'movement_type' => $counterDelta > 0 ? 'adjustment_in' : 'adjustment_out',
                'quantity_delta' => $counterDelta,
                'package_quantity' => null,
                'moved_at' => now(),
                'reference_code' => $revCode,
                'notes' => mb_substr('Reversal of movement #'.$id.': '.$reason, 0, 500),
                'created_by' => $actor->id,
                'created_at' => now(),
            ]);

            $this->auditLogger->write($actor, 'reverse', 'inventory_movements', $reversalId, [
                'reversed_movement_id' => $id,
                'on_hand_units' => (float) $lot->on_hand_units,
            ], [
                'quantity_delta' => $counterDelta,
                'on_hand_units' => $newOnHand,
                'reason' => $reason,
            ], $request);

            return [
                'id' => $reversalId,
                'reversed_movement_id' => $id,
                'on_hand_units' => $newOnHand,
            ];
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return ApiResponse::success($result);
    }

    private function actor(): User|JsonResponse
    {
        /** @var User|null $user */
        $user = auth()->guard('web')->user();
        if (! $user || $user->role === 'receiving') {
            return ApiResponse::forbidden('Community health inventory is only accessible to authorized BHW and admin accounts.');
        }

        return $user;
    }
}

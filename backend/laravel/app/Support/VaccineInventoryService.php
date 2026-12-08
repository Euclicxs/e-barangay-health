<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class VaccineInventoryService
{
    public function __construct(private readonly AuditLogger $auditLogger) {}

    public function consumeDose(
        int $recordId,
        string $vaccineCode,
        int $lotId,
        string $administeredDate,
        User $actor,
        Request $request,
    ): void {
        $lot = DB::table('inventory_lots as l')
            ->join('inventory_items as i', 'i.id', '=', 'l.item_id')
            ->where('l.id', $lotId)
            ->lockForUpdate()
            ->first([
                'l.id',
                'l.item_id',
                'l.expiry_date',
                'l.on_hand_units',
                'l.status as lot_status',
                'i.item_code',
                'i.category',
                'i.status as item_status',
            ]);
        if (! $lot) {
            throw new VaccineInventoryException('Vaccine stock lot not found.', 'NOT_FOUND', 404);
        }
        if ($lot->category !== 'vaccine' || strtoupper((string) $lot->item_code) !== strtoupper($vaccineCode)) {
            throw new VaccineInventoryException('The selected lot does not match this vaccine.', 'VACCINE_LOT_MISMATCH', 422);
        }
        if ($lot->item_status !== 'active' || $lot->lot_status !== 'active') {
            throw new VaccineInventoryException('The selected vaccine lot is not active.', 'VACCINE_LOT_UNAVAILABLE', 409);
        }
        if ($lot->expiry_date !== null
            && ($lot->expiry_date < now()->toDateString() || $administeredDate > $lot->expiry_date)) {
            throw new VaccineInventoryException('Expired vaccine stock cannot be administered.', 'VACCINE_LOT_EXPIRED', 422);
        }
        if ((float) $lot->on_hand_units < 1) {
            throw new VaccineInventoryException('The selected lot has no usable doses remaining.', 'INSUFFICIENT_STOCK', 409);
        }

        $remaining = (float) $lot->on_hand_units - 1;
        DB::table('inventory_lots')->where('id', $lotId)->update([
            'on_hand_units' => $remaining,
            'status' => $remaining <= 0 ? 'exhausted' : 'active',
            'updated_at' => now(),
        ]);
        $movementId = (int) DB::table('inventory_movements')->insertGetId([
            'item_id' => $lot->item_id,
            'lot_id' => $lotId,
            'movement_type' => 'administered',
            'quantity_delta' => -1,
            'package_quantity' => null,
            'immunization_record_id' => $recordId,
            'moved_at' => $administeredDate.' 12:00:00',
            'reference_code' => 'IMM-'.$recordId,
            'notes' => 'Dose administered to child.',
            'created_by' => $actor->id,
            'created_at' => now(),
        ]);
        $this->auditLogger->write(
            $actor,
            'administer',
            'inventory_movements',
            $movementId,
            ['lot_id' => $lotId, 'on_hand_units' => (float) $lot->on_hand_units],
            ['movement_type' => 'administered', 'quantity_delta' => -1, 'immunization_record_id' => $recordId],
            $request,
        );
    }

    public function hasLinkedDoseMovement(int $recordId): bool
    {
        return DB::table('inventory_movements')
            ->where('immunization_record_id', $recordId)
            ->where('movement_type', 'administered')
            ->exists();
    }

    public function hasActiveDoseMovement(int $recordId): bool
    {
        return $this->activeDoseMovement($recordId) !== null;
    }

    public function reverseDose(int $recordId, string $reason, User $actor, Request $request): bool
    {
        $movement = $this->activeDoseMovement($recordId, true);
        if (! $movement) {
            return false;
        }

        $lot = DB::table('inventory_lots')->where('id', $movement->lot_id)->lockForUpdate()->first();
        if (! $lot) {
            throw new VaccineInventoryException('The original vaccine lot could not be found.', 'INVENTORY_INTEGRITY_ERROR', 409);
        }
        $remaining = (float) $lot->on_hand_units + abs((float) $movement->quantity_delta);
        DB::table('inventory_lots')->where('id', $lot->id)->update([
            'on_hand_units' => $remaining,
            'status' => $lot->status === 'exhausted' ? 'active' : $lot->status,
            'updated_at' => now(),
        ]);
        $reversalId = (int) DB::table('inventory_movements')->insertGetId([
            'item_id' => $movement->item_id,
            'lot_id' => $movement->lot_id,
            'movement_type' => 'adjustment_in',
            'quantity_delta' => abs((float) $movement->quantity_delta),
            'package_quantity' => null,
            'immunization_record_id' => null,
            'moved_at' => now(),
            'reference_code' => 'REV-'.$movement->id,
            'notes' => mb_substr('Reversal of movement '.$movement->id.': '.$reason, 0, 500),
            'created_by' => $actor->id,
            'created_at' => now(),
        ]);
        $this->auditLogger->write(
            $actor,
            'reverse',
            'inventory_movements',
            $reversalId,
            ['reversed_movement_id' => (int) $movement->id, 'on_hand_units' => (float) $lot->on_hand_units],
            ['quantity_delta' => abs((float) $movement->quantity_delta), 'reason' => $reason],
            $request,
        );

        return true;
    }

    private function activeDoseMovement(int $recordId, bool $lock = false): ?object
    {
        $movements = DB::table('inventory_movements')
            ->where('immunization_record_id', $recordId)
            ->where('movement_type', 'administered')
            ->orderByDesc('id');
        if ($lock) {
            $movements->lockForUpdate();
        }
        foreach ($movements->get() as $movement) {
            if (! DB::table('inventory_movements')->where('reference_code', 'REV-'.$movement->id)->exists()) {
                return $movement;
            }
        }

        return null;
    }
}

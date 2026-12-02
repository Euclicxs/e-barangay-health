<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class AuditLogger
{
    public function write(
        User $actor,
        string $action,
        string $entityType,
        ?int $entityId,
        ?array $oldValue,
        ?array $newValue,
        Request $request,
    ): void {
        DB::table('audit_logs')->insert([
            'user_id' => $actor->id,
            'actor_role' => $actor->role,
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'record_identifier' => $this->recordIdentifier($entityId, $oldValue, $newValue),
            'old_value' => $oldValue === null ? null : json_encode($oldValue, JSON_THROW_ON_ERROR),
            'new_value' => $newValue === null ? null : json_encode($newValue, JSON_THROW_ON_ERROR),
            'ip' => substr((string) $request->ip(), 0, 45),
            'user_agent' => substr((string) $request->userAgent(), 0, 255),
            'created_at' => now(),
        ]);
    }

    private function recordIdentifier(?int $entityId, ?array $oldValue, ?array $newValue): ?string
    {
        if ($entityId !== null) {
            return (string) $entityId;
        }

        $values = $newValue ?? $oldValue ?? [];
        foreach (['username', 'purok_key', 'referral_code', 'patient_code'] as $key) {
            if (isset($values[$key])) {
                return (string) $values[$key];
            }
        }

        return null;
    }
}

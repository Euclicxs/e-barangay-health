<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

final class PurokAccess
{
    public function idsFor(User $user): array
    {
        $ids = $user->role === 'admin'
            ? DB::table('puroks')->pluck('id')->all()
            : DB::table('bhw_puroks')->where('bhw_id', $user->id)->pluck('purok_id')->all();

        return array_map('intval', $ids);
    }

    public function keysFor(User $user): array
    {
        if ($user->role === 'admin') {
            return DB::table('puroks')->orderBy('name')->pluck('purok_key')->all();
        }

        return DB::table('bhw_puroks')
            ->join('puroks', 'puroks.id', '=', 'bhw_puroks.purok_id')
            ->where('bhw_puroks.bhw_id', $user->id)
            ->orderBy('puroks.name')
            ->pluck('puroks.purok_key')
            ->all();
    }

    public function contains(User $user, int $purokId): bool
    {
        return in_array($purokId, $this->idsFor($user), true);
    }
}

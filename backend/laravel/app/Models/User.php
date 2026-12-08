<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;

#[Fillable([
    'username',
    'role',
    'first_name',
    'middle_initial',
    'last_name',
    'contact',
    'dob',
    'status',
    'must_change_password',
])]
#[Hidden(['password_hash'])]
class User extends Authenticatable
{
    use SoftDeletes;

    public function puroks()
    {
        return $this->belongsToMany(Purok::class, 'bhw_puroks', 'bhw_id', 'purok_id');
    }

    protected function casts(): array
    {
        return [
            'dob' => 'date',
            'must_change_password' => 'boolean',
            'last_login_at' => 'datetime',
            'password_changed_at' => 'datetime',
        ];
    }

    public function getAuthPasswordName(): string
    {
        return 'password_hash';
    }
}

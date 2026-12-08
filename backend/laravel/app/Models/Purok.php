<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Purok extends Model
{
    public $timestamps = false;
    protected $guarded = [];

    public function users()
    {
        return $this->belongsToMany(User::class, 'bhw_puroks', 'purok_id', 'bhw_id');
    }

    public function patients()
    {
        return $this->hasMany(Patient::class);
    }
}

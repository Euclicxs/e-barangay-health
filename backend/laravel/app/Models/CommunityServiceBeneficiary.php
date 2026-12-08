<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CommunityServiceBeneficiary extends Model
{
    protected $guarded = [];

    public function patient()
    {
        return $this->belongsTo(Patient::class);
    }

    public function purok()
    {
        return $this->belongsTo(Purok::class, 'registered_purok_id');
    }
}

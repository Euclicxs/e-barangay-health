<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Patient extends Model
{
    use SoftDeletes;
    protected $guarded = [];

    public function purok()
    {
        return $this->belongsTo(Purok::class);
    }

    public function children()
    {
        return $this->hasMany(Child::class);
    }

    public function maternalRecords()
    {
        return $this->hasMany(MaternalRecord::class);
    }

    public function communityBeneficiaries()
    {
        return $this->hasMany(CommunityServiceBeneficiary::class);
    }
}

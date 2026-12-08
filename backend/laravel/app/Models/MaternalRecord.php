<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class MaternalRecord extends Model
{
    use SoftDeletes;
    protected $guarded = [];

    public function patient()
    {
        return $this->belongsTo(Patient::class);
    }

    public function purok()
    {
        return $this->belongsTo(Purok::class);
    }

    public function prenatalVisits()
    {
        return $this->hasMany(PrenatalVisit::class);
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InventoryItem extends Model
{
    protected $guarded = [];

    public function lots()
    {
        return $this->hasMany(InventoryLot::class, 'item_id');
    }
}

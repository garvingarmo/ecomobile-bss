<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CarrierFunction extends Model
{
    protected $fillable = ['carrier_id', 'function', 'carrier_call', 'offered', 'enabled', 'async', 'changes', 'notes'];

    protected function casts(): array
    {
        return ['offered' => 'boolean', 'enabled' => 'boolean', 'async' => 'boolean', 'changes' => 'boolean'];
    }
}

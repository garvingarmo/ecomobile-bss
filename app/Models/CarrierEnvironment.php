<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CarrierEnvironment extends Model
{
    protected $fillable = ['carrier_id', 'name', 'base_url', 'credential_names', 'ip_registered', 'verify_tls', 'notes'];

    protected function casts(): array
    {
        return ['ip_registered' => 'boolean', 'verify_tls' => 'boolean'];
    }
}

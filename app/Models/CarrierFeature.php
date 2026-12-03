<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A carrier feature (SOC): Wi-Fi Calling, hotspot, international, … */
class CarrierFeature extends Model
{
    public const KINDS = ['wifi_calling', 'hotspot', 'intl_calling', 'voicemail', 'roaming_block', 'throttle', 'other'];

    protected $fillable = ['carrier_id', 'code', 'name', 'kind', 'default_on', 'needs', 'excludes', 'order_rule',
        'monthly_cents', 'status'];

    protected function casts(): array
    {
        return ['default_on' => 'boolean', 'needs' => 'array', 'excludes' => 'array'];
    }
}

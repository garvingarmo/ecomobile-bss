<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Settings → Integrations: plain overrides and information for one integration. Never secrets. */
class Integration extends Model
{
    protected $fillable = ['key', 'settings', 'info', 'updated_by'];

    protected function casts(): array
    {
        return ['settings' => 'array', 'info' => 'array'];
    }
}

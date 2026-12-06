<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Settings → Integrations: plain overrides, information and the keys entered on the page for one integration.
 * `secrets` is encrypted with APP_KEY and never shown again; `secrets_meta` holds only length, who and when.
 */
class Integration extends Model
{
    protected $fillable = ['key', 'settings', 'info', 'secrets', 'secrets_meta', 'updated_by'];

    protected $hidden = ['secrets'];

    protected function casts(): array
    {
        return ['settings' => 'array', 'info' => 'array', 'secrets' => 'encrypted:array', 'secrets_meta' => 'array'];
    }
}

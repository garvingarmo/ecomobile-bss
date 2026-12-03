<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A system allowed to call the BSS API (dealer portal, My Account, self-activation). */
class Channel extends Model
{
    protected $fillable = ['code', 'name', 'key_id', 'secret', 'active', 'last_used_at'];

    protected $hidden = ['secret'];

    protected function casts(): array
    {
        return [
            'secret' => 'encrypted',
            'active' => 'boolean',
            'last_used_at' => 'datetime',
        ];
    }
}

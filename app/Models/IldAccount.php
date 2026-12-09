<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A line's NetworkIP PIN (international calling). The PIN is encrypted. */
class IldAccount extends Model
{
    protected $fillable = ['line_id', 'pin', 'netip_account_id', 'registered_msisdn', 'status', 'last_error', 'attempts', 'next_try_at'];

    protected $hidden = ['pin'];

    protected function casts(): array
    {
        return ['pin' => 'encrypted', 'next_try_at' => 'datetime'];
    }

    public function line(): BelongsTo
    {
        return $this->belongsTo(Line::class);
    }
}

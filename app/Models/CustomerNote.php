<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A staff note on a customer (optionally about one line). Notes are never deleted: they are voided, with who and when. */
class CustomerNote extends Model
{
    public const UPDATED_AT = null;

    public const TYPES = ['general' => 'General', 'call' => 'Call', 'billing' => 'Billing', 'port' => 'Port', 'complaint' => 'Complaint'];

    protected $fillable = ['customer_id', 'line_id', 'type', 'body', 'pinned', 'by', 'voided_at', 'voided_by'];

    protected function casts(): array
    {
        return ['pinned' => 'boolean', 'voided_at' => 'datetime'];
    }

    public function line(): BelongsTo
    {
        return $this->belongsTo(Line::class);
    }
}

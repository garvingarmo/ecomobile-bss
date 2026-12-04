<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LineEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['line_id', 'event', 'summary', 'detail', 'by'];

    protected function casts(): array
    {
        return ['detail' => 'array', 'created_at' => 'datetime'];
    }

    public function line(): BelongsTo
    {
        return $this->belongsTo(Line::class);
    }
}

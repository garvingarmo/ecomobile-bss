<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A change waiting for a second person: SIM / eSIM swap (App\Http\Controllers\Staff\LineRequestController). */
class LineRequest extends Model
{
    public const KINDS = ['sim_swap' => 'New SIM', 'esim_swap' => 'New eSIM'];

    protected $fillable = ['line_id', 'kind', 'detail', 'reason', 'requested_by', 'status', 'decided_by', 'decided_at', 'outcome'];

    protected function casts(): array
    {
        return ['detail' => 'encrypted:array', 'decided_at' => 'datetime'];
    }

    public function line(): BelongsTo
    {
        return $this->belongsTo(Line::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** An activation order: one customer, 1–10 lines (docs/portal-activation-spec.md). */
class Order extends Model
{
    public const STATUSES = ['processing' => 'Processing', 'done' => 'Completed', 'waiting' => 'Waiting', 'partial' => 'Partly done', 'failed' => 'Failed'];

    protected $fillable = ['kind', 'status', 'customer_id', 'customer', 'line_count', 'retail_cents', 'paid', 'channel', 'dealer_ref', 'message', 'created_by'];

    protected function casts(): array
    {
        return ['customer' => 'array', 'paid' => 'boolean'];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(OrderLine::class)->orderBy('line_no');
    }

    public function customerRecord(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    /** From its lines (the portal's rule): processing while any line is pending / checking; then done, waiting, partial or failed. */
    public function refreshStatus(): void
    {
        $s = $this->lines()->pluck('status');
        $ok = $s->filter(fn ($v) => in_array($v, ['active', 'port_pending'], true))->count();
        $wait = $s->filter(fn ($v) => $v === 'waiting')->count();
        $status = match (true) {
            $s->contains(fn ($v) => in_array($v, ['pending', 'checking'], true)) => 'processing',
            $ok === $s->count() => 'done',
            $ok + $wait === $s->count() => 'waiting',
            $ok + $wait > 0 => 'partial',
            default => 'failed',
        };
        $this->update(['status' => $status, 'message' => "{$ok} of {$s->count()} line(s) activated".($wait ? ", {$wait} waiting" : '').'.']);
    }

    public function label(): string
    {
        return '#'.$this->id;
    }
}

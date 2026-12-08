<?php

namespace App\Models;

use App\Suppliers\Address;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A number brought from another carrier onto a BSS line. The old account number and PIN are encrypted, never shown. */
class PortIn extends Model
{
    public const OPEN = ['pending', 'confirmed', 'delayed', 'resolution_required', 'unknown'];

    public const LABELS = ['pending' => 'In progress', 'confirmed' => 'Confirmed', 'delayed' => 'Delayed', 'resolution_required' => 'Needs a fix',
        'unknown' => 'In progress', 'completed' => 'Completed', 'cancelled' => 'Cancelled', 'failed' => 'Refused'];

    protected $fillable = ['line_id', 'carrier_id', 'msisdn', 'status', 'carrier_status', 'old_account', 'old_pin', 'first_name', 'last_name',
        'billing', 'authorized_by', 'order_id', 'pay_on_completion', 'checks', 'last_checked_at', 'completed_at', 'cancelled_at', 'created_by'];

    protected $hidden = ['old_account', 'old_pin'];

    protected function casts(): array
    {
        return ['old_account' => 'encrypted', 'old_pin' => 'encrypted', 'billing' => 'array', 'pay_on_completion' => 'boolean',
            'last_checked_at' => 'datetime', 'completed_at' => 'datetime', 'cancelled_at' => 'datetime'];
    }

    public function line(): BelongsTo
    {
        return $this->belongsTo(Line::class);
    }

    public function carrier(): BelongsTo
    {
        return $this->belongsTo(Carrier::class);
    }

    public function open(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    public function billingAddress(): Address
    {
        $b = (array) $this->billing;

        return new Address((string) ($b['street1'] ?? ''), ($b['street2'] ?? null) ?: null, (string) ($b['city'] ?? ''), (string) ($b['state'] ?? ''), (string) ($b['zip'] ?? ''));
    }

    public function number(): string
    {
        return preg_replace('/^(\d{3})(\d{3})(\d{4})$/', '($1) $2-$3', $this->msisdn) ?? $this->msisdn;
    }
}

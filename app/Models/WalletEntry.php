<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One movement of the account wallet (never changed once written; a correction is a new entry). */
class WalletEntry extends Model
{
    public const UPDATED_AT = null;

    public const TYPES = ['payment' => 'Payment', 'pin' => 'PIN', 'refund' => 'Refund', 'adjustment' => 'Adjustment', 'reversal' => 'Reversal',
        'activation' => 'Activation', 'renewal' => 'Renewal', 'plan_change' => 'Plan change', 'restore' => 'Restore', 'fee' => 'Fee',
        'refund_out' => 'Refund paid out'];

    protected $fillable = ['customer_id', 'line_id', 'kind', 'type', 'amount_cents', 'balance_cents', 'reference', 'channel', 'method', 'note', 'by'];

    public function line(): BelongsTo
    {
        return $this->belongsTo(Line::class);
    }

    public function signed(): int
    {
        return $this->kind === 'credit' ? $this->amount_cents : -$this->amount_cents;
    }
}

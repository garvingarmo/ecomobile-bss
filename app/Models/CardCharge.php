<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One charge of a card on file (docs/payments.md). */
class CardCharge extends Model
{
    protected $fillable = ['customer_id', 'customer_card_id', 'gateway', 'reference', 'amount_cents', 'status', 'gateway_ref', 'message', 'refunded_cents', 'wallet_entry_id', 'note', 'by'];

    public function card()
    {
        return $this->belongsTo(CustomerCard::class, 'customer_card_id');
    }

    public function refundable(): int
    {
        return $this->status === 'succeeded' ? max(0, $this->amount_cents - $this->refunded_cents) : 0;
    }
}

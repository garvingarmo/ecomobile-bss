<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A card on file, as a gateway token (docs/payments.md). Never a card number or CVV. */
class CustomerCard extends Model
{
    public const GATEWAYS = ['payflow' => 'Payflow Pro', 'stripe' => 'Stripe', 'telgoo5' => 'Telgoo5'];

    protected $fillable = ['customer_id', 'gateway', 'token', 'customer_token', 'brand', 'last4', 'exp_month', 'exp_year', 'name', 'billing_zip',
        'is_primary', 't5_card_id', 'status', 'checks', 'added_by', 'verified_at', 'removed_at', 'removed_by'];

    protected $hidden = ['token', 'customer_token'];

    protected function casts(): array
    {
        return ['token' => 'encrypted', 'customer_token' => 'encrypted', 'is_primary' => 'boolean', 'verified_at' => 'datetime', 'removed_at' => 'datetime'];
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function label(): string
    {
        return trim(($this->brand ?: 'Card').' •'.($this->last4 ?: '????'));
    }

    public function expires(): ?string
    {
        return $this->exp_month && $this->exp_year ? str_pad((string) $this->exp_month, 2, '0', STR_PAD_LEFT).'/'.substr((string) $this->exp_year, -2) : null;
    }

    public function expired(): bool
    {
        return $this->exp_month && $this->exp_year && now()->startOfMonth()->gt(\Illuminate\Support\Carbon::create($this->exp_year, $this->exp_month, 1));
    }
}

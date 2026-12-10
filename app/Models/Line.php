<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A line activated in the BSS. See App\Lines\LineService for what changes it. */
class Line extends Model
{
    public const STATUSES = ['activating', 'porting', 'pending_payment', 'active', 'hotlined', 'suspended', 'deactivated', 'failed'];

    protected $fillable = ['customer_id', 'carrier_id', 'plan_id', 'carrier_plan_id', 'home_billing_code_id', 'billing_code_id', 'msisdn', 'iccid', 'imei', 'make_model', 'is_esim',
        'zip', 'status', 'hotlined', 'wifi_calling', 'e911', 'paid_through', 'activated_at', 'suspended_at', 'attention', 'label', 'created_by', 'managed_by', 't5_enrollment_id'];

    protected $attributes = ['managed_by' => 'bss'];

    protected function casts(): array
    {
        return ['hotlined' => 'boolean', 'is_esim' => 'boolean', 'e911' => 'array', 'paid_through' => 'datetime', 'activated_at' => 'datetime', 'suspended_at' => 'datetime',
            't5_checked_at' => 'datetime', 't5_diff' => 'array', 't5_data' => 'array'];
    }

    /** Still run by Telgoo5 (docs/telgoo5-bridge.md): the BSS only reads it and passes actions through. */
    /**
     * Who uses this line: Telgoo5's holder of the line (a family member keeps its own name, contact and Telgoo5 account
     * number), else the account holder. Keys: name, email, phone, customer_id, account_no, address, own (true when
     * the details are the line's own, not the account's).
     *
     * @return array<string, mixed>
     */
    public function holder(): array
    {
        $own = (array) (((array) ($this->t5_data ?? []))['holder'] ?? []);
        if ($own !== []) {
            return $own + ['own' => true];
        }
        $c = $this->customer;

        return array_filter(['name' => $c?->name(), 'email' => $c?->email, 'phone' => $c?->phone,
            'account_no' => $c?->t5_account_number], fn ($v) => $v !== null && $v !== '') + ['own' => false];
    }

    public function byTelgoo5(): bool
    {
        return $this->managed_by === 'telgoo5' || $this->customer?->managed_by === 'telgoo5';
    }

    public function ildAccount(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(IldAccount::class);
    }

    protected static function booted(): void
    {
        // a number set or changed, or a line started: its NetworkIP PIN is created / re-linked right after (App\Ild\IldService)
        static::saved(function (Line $line) {
            // NetworkIP follows the line (owner, Dec 10 2026): activation / reactivation / number change / renewal -> account,
            // number and bundled international calling; deactivation -> the number comes off the account
            $ild = ($line->wasChanged('msisdn') || $line->wasChanged('status') || $line->wasChanged('paid_through') || $line->wasRecentlyCreated)
                && config('services.networkip.enabled');
            // the line's own enrollment ID first (EN + 7 digits from the row number): NetworkIP's account carries it
            if ($line->enrollment_id === null) {
                $line->forceFill(['enrollment_id' => 'EN'.(1_000_000 + $line->id)])->saveQuietly();
            }
            if ($ild) {
                $id = $line->id;
                dispatch(function () use ($id) {
                    if ($l = Line::with(['carrier', 'plan.linkedAddons'])->find($id)) {
                        app(\App\Ild\IldService::class)->sync($l, 'line change');
                    }
                })->afterCommit();
            }
        });
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function portIn(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(PortIn::class)->latestOfMany();
    }

    public function carrier(): BelongsTo
    {
        return $this->belongsTo(Carrier::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function carrierPlan(): BelongsTo
    {
        return $this->belongsTo(CarrierPlan::class);
    }

    public function homeBillingCode(): BelongsTo
    {
        return $this->belongsTo(CarrierBillingCode::class, 'home_billing_code_id');
    }

    public function billingCode(): BelongsTo
    {
        return $this->belongsTo(CarrierBillingCode::class, 'billing_code_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(LineEvent::class)->orderByDesc('id');
    }

    /** The line's E911 address in one line, or null. */
    public function e911Text(): ?string
    {
        $a = $this->e911;
        if (! $a) {
            return null;
        }

        return implode(', ', array_filter([$a['street1'] ?? null, $a['street2'] ?? null, $a['city'] ?? null, trim(($a['state'] ?? '').' '.($a['zip'] ?? ''))]));
    }

    /** The phone number as (555) 123-4567, or "not known yet". */
    /** The number for display: in service, or the former number of a past line, or "No number yet". */
    public function numberLabel(): string
    {
        if ($this->msisdn) {
            return $this->number();
        }
        $former = (string) ($this->t5_data['former_mdn'] ?? '');

        return $former !== '' ? preg_replace('/^(\d{3})(\d{3})(\d{4})$/', '($1) $2-$3', $former).' (former)' : 'No number yet';
    }

    public function number(): string
    {
        $d = preg_replace('/\D/', '', (string) $this->msisdn);
        if (strlen($d) === 11 && $d[0] === '1') {
            $d = substr($d, 1);
        }

        return strlen($d) === 10 ? '('.substr($d, 0, 3).') '.substr($d, 3, 3).'-'.substr($d, 6) : ($this->msisdn ?: 'not known yet');
    }
}

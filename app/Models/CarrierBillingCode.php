<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A carrier billing code (PWG cost plan): wholesale rate and rules for each line that has it. */
class CarrierBillingCode extends Model
{
    public const STATUSES = ['live', 'retired'];

    protected $fillable = ['carrier_id', 'code', 'name', 'status', 'is_default', 'rules'];

    protected function casts(): array
    {
        return ['is_default' => 'boolean'];
    }

    public function carrier(): BelongsTo
    {
        return $this->belongsTo(Carrier::class);
    }

    public function costs(): HasMany
    {
        return $this->hasMany(CarrierBillingCodeCost::class)->orderByDesc('effective_from')->orderByDesc('id');
    }

    /** Monthly rate in cents on a date (history kept), or null. */
    public function costOn(?string $date = null): ?int
    {
        $date ??= now()->toDateString();

        return $this->hasMany(CarrierBillingCodeCost::class)
            ->whereDate('effective_from', '<=', $date)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $date))
            ->orderByDesc('effective_from')->orderByDesc('id')
            ->value('monthly_cents');
    }

    /** A new rate from a date: the open rate ends the day before. */
    public function setCost(int $cents, string $from, string $by, ?string $note = null): void
    {
        CarrierBillingCodeCost::where('carrier_billing_code_id', $this->id)->whereNull('effective_to')->whereDate('effective_from', '<', $from)
            ->update(['effective_to' => date('Y-m-d', strtotime($from.' -1 day'))]);
        CarrierBillingCodeCost::where('carrier_billing_code_id', $this->id)->whereDate('effective_from', $from)->delete();   // same day: replace
        CarrierBillingCodeCost::create(['carrier_billing_code_id' => $this->id, 'monthly_cents' => $cents, 'effective_from' => $from,
            'set_by' => mb_substr($by, 0, 150), 'note' => $note]);
    }

    /** Make this the carrier's default code (the only one). */
    public function makeDefault(): void
    {
        self::where('carrier_id', $this->carrier_id)->where('id', '!=', $this->id)->update(['is_default' => false]);
        $this->forceFill(['is_default' => true])->save();
    }
}

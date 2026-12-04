<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A carrier billing code (PWG cost plan): wholesale rate and rules for each line that has it. */
class CarrierBillingCode extends Model
{
    public const STATUSES = ['live', 'retired'];

    protected $fillable = ['carrier_id', 'code', 'name', 'status', 'rules', 'pooled', 'unit', 'included_units', 'unlimited_talk',
        'unlimited_text', 'overage_micros', 'rate_minute_micros', 'rate_text_micros', 'rate_mb_micros', 'min_arpu_cents', 'tiers'];

    /** The rule fields, in the order they are shown and loaded. */
    public const RULE_FIELDS = ['pooled', 'unit', 'included_units', 'unlimited_talk', 'unlimited_text', 'overage_micros',
        'rate_minute_micros', 'rate_text_micros', 'rate_mb_micros', 'min_arpu_cents', 'tiers'];

    public const UNITS = ['units' => 'MB and minutes together', 'mb' => 'MB'];

    protected function casts(): array
    {
        return ['pooled' => 'boolean', 'unlimited_talk' => 'boolean', 'unlimited_text' => 'boolean', 'tiers' => 'array'];
    }

    /** The rules in one line: "Pooled · 500 units · $0.005 over" / "Per use · $0.009 a minute, …". */
    public function summary(): string
    {
        if ($this->rate_minute_micros !== null || $this->rate_text_micros !== null || $this->rate_mb_micros !== null) {
            return 'Per use · '.implode(', ', array_filter([
                $this->rate_minute_micros !== null ? self::rate($this->rate_minute_micros).' a minute' : null,
                $this->rate_text_micros !== null ? self::rate($this->rate_text_micros).' a text' : null,
                $this->rate_mb_micros !== null ? self::rate($this->rate_mb_micros).' an MB' : null,
            ]));
        }
        if ($this->unit === null) {
            return 'No rules entered';
        }
        $included = $this->included_units === null ? null
            : ($this->unit === 'mb' ? \App\Support\Fmt::data($this->included_units) : number_format($this->included_units).' units');

        return implode(' · ', array_filter([
            $this->pooled ? 'Pooled' : 'Per line',
            $this->unlimited_talk && $this->unlimited_text ? 'unlimited talk and text' : ($this->unlimited_text ? 'unlimited text' : null),
            $included, $this->tiers ? count($this->tiers).' tiers' : null,
            $this->overage_micros !== null ? self::rate($this->overage_micros).' over' : null,
            $this->min_arpu_cents !== null ? 'min ARPU '.\App\Support\Fmt::money($this->min_arpu_cents) : null,
        ]));
    }

    /** Dollars per unit from micro-dollars: 5000 → "$0.005". */
    public static function rate(?int $micros): string
    {
        if ($micros === null) {
            return '–';
        }
        [$whole, $dec] = explode('.', number_format($micros / 1_000_000, 6, '.', ''));
        $dec = rtrim($dec, '0');

        return '$'.$whole.'.'.str_pad($dec, 2, '0');   // $0.005, $0.0095, $0.01, $0.03
    }

    /**
     * Estimated monthly cost in cents for one line with this usage, from the rules. A pooled code is estimated as if the
     * whole pool used what this line uses (the pool average); the weekly review works on whole pools.
     *
     * @return array{cents: int, detail: string}
     */
    public function estimate(int $minutes, int $texts, int $mb): array
    {
        $mrc = (int) ($this->costOn() ?? 0);
        if ($this->rate_minute_micros !== null || $this->rate_text_micros !== null || $this->rate_mb_micros !== null) {
            $use = ($this->unlimited_talk ? 0 : $minutes * (int) $this->rate_minute_micros)
                + ($this->unlimited_text ? 0 : $texts * (int) $this->rate_text_micros) + $mb * (int) $this->rate_mb_micros;
            $cents = $mrc + (int) round($use / 10_000);

            return ['cents' => $cents, 'detail' => \App\Support\Fmt::money($mrc).' + use '.\App\Support\Fmt::money((int) round($use / 10_000))];
        }
        $units = $this->unit === 'mb' ? $mb : $minutes + $mb;
        $over = $this->included_units !== null ? max(0, $units - $this->included_units) : 0;
        $overCents = (int) round($over * (int) $this->overage_micros / 10_000);

        return ['cents' => $mrc + $overCents, 'detail' => \App\Support\Fmt::money($mrc).($over ? ' + '.number_format($over).' over × '.self::rate($this->overage_micros).' = '.\App\Support\Fmt::money($overCents) : ', within '.number_format((int) $this->included_units))];
    }

    public function carrier(): BelongsTo
    {
        return $this->belongsTo(Carrier::class);
    }

    public function plans(): HasMany
    {
        return $this->hasMany(CarrierPlan::class, 'billing_code_id');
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

}

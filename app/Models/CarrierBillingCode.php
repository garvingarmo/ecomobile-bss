<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A carrier billing code (PWG cost plan): wholesale rate and rules for each line that has it. */
class CarrierBillingCode extends Model
{
    public const STATUSES = ['live', 'retired'];

    protected $fillable = ['carrier_id', 'code', 'name', 'status', 'rules', 'pooled', 'talk_mode', 'talk_included', 'text_mode',
        'text_included', 'data_mode', 'data_included', 'shared_units', 'shared_overage_micros', 'rate_minute_micros',
        'rate_text_micros', 'rate_mb_micros', 'min_arpu_cents', 'tiers'];

    /** The rule fields, in the order they are shown and loaded. */
    public const RULE_FIELDS = ['pooled', 'talk_mode', 'talk_included', 'text_mode', 'text_included', 'data_mode', 'data_included',
        'shared_units', 'shared_overage_micros', 'rate_minute_micros', 'rate_text_micros', 'rate_mb_micros', 'min_arpu_cents', 'tiers'];

    /** How a service is charged on this code. */
    public const MODES = [
        'unlimited' => 'Unlimited',
        'included' => 'Included amount',
        'shared' => 'Shared allowance',
        'per_use' => 'Pay per use',
        'none' => 'Not available',
    ];

    /** Each service: label, its rate column, the unit of one use (singular, plural). */
    public const SERVICES = [
        'talk' => ['label' => 'Voice', 'rate' => 'rate_minute_micros', 'one' => 'minute', 'many' => 'minutes'],
        'text' => ['label' => 'Text', 'rate' => 'rate_text_micros', 'one' => 'text', 'many' => 'texts'],
        'data' => ['label' => 'Data', 'rate' => 'rate_mb_micros', 'one' => 'MB', 'many' => 'MB'],
    ];

    protected function casts(): array
    {
        return ['pooled' => 'boolean', 'tiers' => 'array'];
    }

    /** Services that count toward the shared allowance, e.g. ['talk', 'data']. */
    public function sharedServices(): array
    {
        return array_values(array_filter(array_keys(self::SERVICES), fn ($s) => $this->{$s.'_mode'} === 'shared'));
    }

    /** "Voice + data" for the shared services. */
    public function sharedLabel(): string
    {
        return ucfirst(strtolower(implode(' + ', array_map(fn ($s) => self::SERVICES[$s]['label'], $this->sharedServices()))));
    }

    /** What the tiers set: the shared allowance when there is one, else the data allowance. */
    public function tiersOn(): string
    {
        return $this->sharedServices() ? 'shared' : 'data';
    }

    /** One service in words: "Unlimited", "1 GB, then $0.0095 an MB", "$0.009 a minute", "In the shared allowance". */
    public function describe(string $service): string
    {
        $s = self::SERVICES[$service];
        $rate = $this->{$s['rate']};
        $amount = fn ($n) => $service === 'data' ? \App\Support\Fmt::data($n) : number_format($n).' '.$s['many'];

        return match ($this->{$service.'_mode'}) {
            'unlimited' => 'Unlimited',
            'included' => ($this->{$service.'_included'} !== null ? $amount($this->{$service.'_included'}) : 'Amount not set')
                .($rate !== null ? ', then '.self::rate($rate).' a'.($s['one'] === 'MB' ? 'n' : '').' '.$s['one'] : ', no overage stated'),
            'shared' => 'In the shared allowance',
            'per_use' => $rate !== null ? self::rate($rate).' a'.($s['one'] === 'MB' ? 'n' : '').' '.$s['one'] : 'Rate not set',
            'none' => 'Not available',
            default => 'Not set',
        };
    }

    /** The shared allowance in words: "500 units (MB + minutes), then $0.005 a unit". */
    public function describeShared(): ?string
    {
        if (! $this->sharedServices()) {
            return null;
        }

        return ($this->shared_units !== null ? number_format($this->shared_units).' units' : 'Amount not set')
            .' ('.implode(' + ', array_map(fn ($s) => self::SERVICES[$s]['many'], $this->sharedServices())).')'
            .($this->shared_overage_micros !== null ? ', then '.self::rate($this->shared_overage_micros).' a unit' : '');
    }

    /** The rules in one line: "Pooled · voice + data 500 units, then $0.005 · text unlimited". */
    public function summary(): string
    {
        if (! $this->talk_mode && ! $this->text_mode && ! $this->data_mode) {
            return 'No rules entered';
        }
        $parts = [$this->pooled ? 'Pooled' : 'Per line'];
        if ($this->sharedServices()) {
            $parts[] = strtolower($this->sharedLabel()).' '.number_format((int) $this->shared_units).' units'
                .($this->shared_overage_micros !== null ? ', then '.self::rate($this->shared_overage_micros) : '');
        }
        foreach (self::SERVICES as $k => $s) {
            if ($this->{$k.'_mode'} && $this->{$k.'_mode'} !== 'shared') {
                $parts[] = strtolower($s['label']).' '.lcfirst($this->describe($k));
            }
        }
        if ($this->tiers) {
            $parts[] = count($this->tiers).' tiers';
        }
        if ($this->min_arpu_cents !== null) {
            $parts[] = 'min ARPU '.\App\Support\Fmt::money($this->min_arpu_cents);
        }

        return implode(' · ', $parts);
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
        $use = ['talk' => $minutes, 'text' => $texts, 'data' => $mb];
        $micros = 0;
        $notes = [];
        foreach (self::SERVICES as $k => $s) {
            $rate = (int) $this->{$s['rate']};
            $u = $use[$k];
            $m = match ($this->{$k.'_mode'}) {
                'per_use' => $u * $rate,
                'included' => max(0, $u - (int) $this->{$k.'_included'}) * $rate,
                default => 0,
            };
            if ($m > 0) {
                $notes[] = strtolower($s['label']).' '.\App\Support\Fmt::money((int) round($m / 10_000));
            }
            if ($u > 0 && $this->{$k.'_mode'} === 'none') {
                $notes[] = strtolower($s['label']).' not available';
            }
            $micros += $m;
        }
        if ($shared = $this->sharedServices()) {
            $units = array_sum(array_map(fn ($s) => $use[$s], $shared));
            $over = max(0, $units - (int) $this->shared_units);
            $m = $over * (int) $this->shared_overage_micros;
            $notes[] = $over ? number_format($over).' units over × '.self::rate($this->shared_overage_micros).' = '.\App\Support\Fmt::money((int) round($m / 10_000))
                : number_format($units).' of '.number_format((int) $this->shared_units).' units';
            $micros += $m;
        }
        $extra = (int) round($micros / 10_000);

        return ['cents' => $mrc + $extra, 'detail' => 'monthly rate '.\App\Support\Fmt::money($mrc).($notes ? ' · '.implode(' · ', $notes) : '')];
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

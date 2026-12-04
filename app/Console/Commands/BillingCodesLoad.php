<?php

namespace App\Console\Commands;

use App\Models\Carrier;
use App\Models\CarrierBillingCode;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Loads a carrier's billing codes and monthly rates from a JSON file (e.g. database/data/pwg-billing-codes.json).
 * Dry run unless --apply. Adds new codes, updates names and rules, starts a new rate from today when it differs.
 * Codes missing from the file are left as they are (retire them on the staff page).
 */
class BillingCodesLoad extends Command
{
    protected $signature = 'billing-codes:load {carrier} {file} {--apply : save; without it nothing is changed}';

    protected $description = 'Load a carrier\'s billing codes and wholesale rates (dry run unless --apply)';

    public function handle(): int
    {
        $carrier = Carrier::where('code', $this->argument('carrier'))->first();
        $json = json_decode((string) @file_get_contents($this->argument('file')), true);
        if ($carrier === null || ! is_array($json['codes'] ?? null)) {
            $this->error($carrier === null ? 'Unknown carrier.' : 'The file is not a billing code file (needs "codes": [...]).');

            return self::FAILURE;
        }
        $apply = (bool) $this->option('apply');
        $this->line($apply ? 'Saving.' : 'DRY RUN: nothing is changed. Add --apply to save.');

        $rows = [];
        $bad = 0;
        foreach ($json['codes'] as $c) {
            $code = strtoupper(trim((string) ($c['code'] ?? '')));
            $cost = $c['monthly_cost'] ?? null;
            $badMode = collect(['talk', 'text', 'data'])->first(fn ($k) => isset($c[$k]) && ! array_key_exists($c[$k], CarrierBillingCode::MODES));
            if (! preg_match('/^[A-Z0-9_-]{1,40}$/', $code) || empty($c['name']) || ! is_numeric($cost) || $cost < 0 || $badMode !== null) {
                $bad++;
                $this->error('Refused: '.json_encode($c));

                continue;
            }
            $cents = (int) round($cost * 100);
            $rules = self::ruleFields($c);
            $bc = CarrierBillingCode::where('carrier_id', $carrier->id)->where('code', $code)->first();
            $now = $bc?->costOn();
            $sameRules = $bc !== null && collect($rules)->every(fn ($v, $k) => $bc->$k == $v);
            $what = $bc === null ? 'new' : (($bc->name === $c['name'] && $bc->rules === ($c['rules'] ?? $bc->rules) && $now === $cents && $sameRules) ? 'unchanged' : 'updated');
            $rows[] = [$code, $c['name'], '$'.number_format($cents / 100, 2).($now !== null && $now !== $cents ? ' (was $'.number_format($now / 100, 2).')' : ''), $what];

            if ($apply && $what !== 'unchanged') {
                DB::transaction(function () use ($bc, $carrier, $code, $c, $cents, $now, $rules) {
                    $bc ??= new CarrierBillingCode(['carrier_id' => $carrier->id, 'code' => $code]);
                    $bc->fill(['name' => $c['name'], 'rules' => $c['rules'] ?? $bc->rules] + $rules)->save();
                    if ($now !== $cents) {
                        $bc->setCost($cents, now()->toDateString(), 'billing-codes:load', 'from '.basename($this->argument('file')));
                    }
                });
            }
        }

        $this->table(['Code', 'Name', 'Monthly', 'Change'], $rows);
        $this->line(count($rows).' code(s) read'.($bad ? ", {$bad} refused" : '').'.');

        return $bad ? self::FAILURE : self::SUCCESS;
    }

    /** The file's rule fields (dollars) as stored values (micro-dollars, cents). */
    private static function ruleFields(array $c): array
    {
        $micros = fn ($d) => $d === null || $d === '' ? null : (int) round(((float) $d) * 1_000_000);

        $int = fn ($k) => isset($c[$k]) && $c[$k] !== '' ? (int) $c[$k] : null;
        $mode = fn ($k) => isset($c[$k]) && array_key_exists($c[$k], CarrierBillingCode::MODES) ? $c[$k] : null;

        return [
            'pooled' => (bool) ($c['pooled'] ?? false),
            'talk_mode' => $mode('talk'), 'talk_included' => $int('talk_included'),
            'text_mode' => $mode('text'), 'text_included' => $int('text_included'),
            'data_mode' => $mode('data'), 'data_included' => $int('data_included'),
            'shared_units' => $int('shared_units'),
            'shared_overage_micros' => $micros($c['shared_overage'] ?? null),
            'rate_minute_micros' => $micros($c['rate_minute'] ?? null),
            'rate_text_micros' => $micros($c['rate_text'] ?? null),
            'rate_mb_micros' => $micros($c['rate_mb'] ?? null),
            'min_arpu_cents' => isset($c['min_arpu']) ? (int) round(((float) $c['min_arpu']) * 100) : null,
            'tiers' => isset($c['tiers']) ? array_map(fn ($t) => ['units' => (int) $t['units'], 'mrc_cents' => (int) round(((float) $t['mrc']) * 100),
                'overage_micros' => $micros($t['overage'] ?? null)], $c['tiers']) : null,
        ];
    }
}

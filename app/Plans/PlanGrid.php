<?php

namespace App\Plans;

use App\Models\Plan;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Throwable;

/**
 * The Plans grid (owner, Dec 9 2026: "bulk edit in a grid / spreadsheet; make my edits and click save"). One row per plan,
 * the cells below editable. Save keeps only the cells that changed, plan by plan, each plan all or nothing, through
 * PlanService (history with the reason). A plan changed by someone else after the grid was opened is skipped, never
 * overwritten.
 */
final class PlanGrid
{
    /** Switch columns: field => short header (the full label is the column's title). */
    public const SWITCHES = ['allow_new' => ['New', 'Sold for new numbers'], 'allow_port_in' => ['Port', 'Sold for port-ins'],
        'esim_allowed' => ['eSIM', 'eSIM allowed'], 'physical_allowed' => ['SIM', 'Physical SIM allowed'],
        'in_activation_wizard' => ['Wizard', 'Shown in the activation wizard'], 'autopay_allowed' => ['Autopay', 'Autopay allowed'],
        'auto_renew_allowed' => ['Renew', 'Auto-renew allowed']];

    public function __construct(private readonly PlanService $plans, private readonly PlanPricing $pricing) {}

    /** A plan's values as the grid shows them (and as Save compares them). */
    public function values(Plan $p): array
    {
        $price = $this->pricing->current($p)['price'] ?? null;
        $v = ['name' => (string) $p->name, 'status' => $p->status, 'price' => $price === null ? '' : number_format($price / 100, 2, '.', ''),
            'display_order' => (string) $p->display_order, 'high_speed_mb' => (string) (int) $p->high_speed_mb,
            'unlimited_data' => $p->unlimited_data ? '1' : '0',
            'talk_minutes' => $p->talk_minutes === null ? '' : (string) $p->talk_minutes, 'unlimited_talk' => $p->unlimited_talk ? '1' : '0',
            'texts' => $p->texts === null ? '' : (string) $p->texts, 'unlimited_text' => $p->unlimited_text ? '1' : '0',
            'account_type' => (string) $p->account_type, 'network' => (string) (($p->networks ?? [])[0] ?? ''),
            'hotspot_mb' => $p->hotspot_mb === null ? '' : (string) $p->hotspot_mb,
            't5_plan_code' => (string) $p->t5_plan_code, 'portal_plan_id' => (string) $p->portal_plan_id];
        foreach (array_keys(Plan::CHANNELS) as $c) {
            $v['ch_'.$c] = in_array($c, (array) $p->channels, true) ? '1' : '0';
        }
        foreach (array_keys(self::SWITCHES) as $f) {
            $v[$f] = $p->$f ? '1' : '0';
        }

        return $v;
    }

    /** Fingerprint of a row as opened: Save skips a plan whose values changed since. */
    public function version(Plan $p): string
    {
        return substr(hash('sha256', json_encode($this->values($p))), 0, 16);
    }

    /**
     * @param  array<string, array<string, string>>  $rows  code => cells (+ '_v' the version when opened)
     * @return array{saved: list<string>, skipped: list<string>, unchanged: int}
     */
    public function save(Collection $plans, array $rows, string $existingLines, string $by, string $reason): array
    {
        $out = ['saved' => [], 'skipped' => [], 'unchanged' => 0];
        foreach ($plans as $p) {
            $in = $rows[$p->code] ?? null;
            if (! is_array($in)) {
                continue;
            }
            $now = $this->values($p);
            $cells = array_intersect_key(array_map(fn ($x) => trim((string) $x), $in), $now);
            $changed = array_filter($cells, fn ($val, $k) => $val !== $now[$k], ARRAY_FILTER_USE_BOTH);
            if ($changed === []) {
                $out['unchanged']++;

                continue;
            }
            if (! hash_equals($this->version($p), (string) ($in['_v'] ?? ''))) {
                $out['skipped'][] = $p->code.': changed by someone else since you opened the grid; open it again';

                continue;
            }
            try {
                $this->saveRow($p, $changed, $existingLines, $by, $reason);
                $out['saved'][] = $p->code.' ('.implode(', ', array_map(fn ($k) => self::label($k), array_keys($changed))).')';
            } catch (Throwable $e) {
                $out['skipped'][] = $p->code.': '.$e->getMessage();
            }
        }

        return $out;
    }

    private function saveRow(Plan $p, array $changed, string $existingLines, string $by, string $reason): void
    {
        $rules = ['name' => ['required', 'string', 'max:150'], 'status' => ['required', Rule::in(Plan::STATUSES)],
            'price' => ['required', 'numeric', 'min:0', 'max:5000'], 'display_order' => ['required', 'integer', 'min:0', 'max:10000'],
            'high_speed_mb' => ['required', 'integer', 'min:0', 'max:100000000'],
            'talk_minutes' => ['nullable', 'integer', 'min:0', 'max:1000000'], 'texts' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'account_type' => ['required', Rule::in(array_keys(Plan::ACCOUNT_TYPES))], 'network' => ['required', Rule::in(array_keys(Plan::NETWORKS))],
            'unlimited_data' => ['in:0,1'], 'unlimited_talk' => ['in:0,1'], 'unlimited_text' => ['in:0,1'], 'hotspot_mb' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            't5_plan_code' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9._-]+$/'],
            'portal_plan_id' => ['nullable', 'string', 'max:20', 'regex:/^[A-Za-z0-9-]+$/', Rule::unique('plans', 'portal_plan_id')->ignore($p->id)]];
        $v = Validator::make($changed, array_intersect_key($rules, $changed));
        if ($v->fails()) {
            throw new InvalidArgumentException(implode(' ', $v->errors()->all()));
        }
        $details = [];
        foreach (['name', 'display_order', 'high_speed_mb', 't5_plan_code', 'portal_plan_id'] as $f) {
            if (array_key_exists($f, $changed)) {
                $details[$f] = $changed[$f] === '' ? null : ($f === 'display_order' || $f === 'high_speed_mb' ? (int) $changed[$f] : $changed[$f]);
            }
        }
        if (array_key_exists('high_speed_mb', $changed) && (int) $p->data_mb < (int) $changed['high_speed_mb']) {
            $details['data_mb'] = (int) $changed['high_speed_mb'];   // the total is never below the high-speed amount
        }
        foreach (['talk_minutes', 'texts'] as $f) {
            if (array_key_exists($f, $changed)) {
                $details[$f] = $changed[$f] === '' ? null : (int) $changed[$f];
            }
        }
        foreach (['unlimited_data', 'unlimited_talk', 'unlimited_text'] as $f) {
            if (array_key_exists($f, $changed)) {
                $details[$f] = $changed[$f] === '1';
            }
        }
        if (array_key_exists('account_type', $changed)) {
            $details['account_type'] = $changed['account_type'];
        }
        if (array_key_exists('network', $changed)) {
            $details['networks'] = [$changed['network']];
        }
        if (array_key_exists('hotspot_mb', $changed)) {
            $details['hotspot_mb'] = $changed['hotspot_mb'] === '' ? null : (int) $changed['hotspot_mb'];
        }
        if (array_filter(array_keys($changed), fn ($k) => str_starts_with($k, 'ch_'))) {
            $channels = [];
            foreach (array_keys(Plan::CHANNELS) as $c) {
                if (($changed['ch_'.$c] ?? (in_array($c, (array) $p->channels, true) ? '1' : '0')) === '1') {
                    $channels[] = $c;
                }
            }
            $details['channels'] = $channels;
        }
        foreach (array_keys(self::SWITCHES) as $f) {
            if (array_key_exists($f, $changed)) {
                $details[$f] = $changed[$f] === '1';
            }
        }
        DB::transaction(function () use ($p, $changed, $details, $existingLines, $by, $reason) {
            if ($details !== []) {
                $this->plans->update($p, $details, $by, $reason);
            }
            if (array_key_exists('price', $changed)) {
                $now = $this->pricing->current($p);
                $this->plans->setPrice($p, ['price' => (int) round((float) $changed['price'] * 100), 'activation_fee' => $now['activation_fee'] ?? 0,
                    'sim_fee' => $now['sim_fee'] ?? 0], null, $existingLines === 'immediate' ? 'immediate' : 'next_renewal', $by, $reason);
            }
            if (array_key_exists('status', $changed)) {
                $this->plans->setStatus($p->fresh(), $changed['status'], $by, $reason);   // refuses a plan not ready to sell
            }
        });
    }

    /** The carrier that delivers the plan: its carrier plans (direct), or the carrier that creates its lines through Telgoo5. */
    public static function carrier(Plan $p): string
    {
        $direct = $p->activeMappings()->map(fn ($m) => $m->carrier->name.' '.$m->carrierPlan->code)->all();
        if ($direct) {
            return implode(', ', $direct);
        }
        if (trim((string) $p->t5_plan_code) !== '') {
            $c = \App\Models\Carrier::where('handled_by', 'telgoo5')->get()->first(fn ($c) => array_intersect((array) $c->networks, (array) $p->networks));

            return ($c?->name ?? 'Telgoo5').' (via Telgoo5)';
        }

        return '–';
    }

    public static function label(string $k): string
    {
        return match (true) {
            str_starts_with($k, 'ch_') => Plan::CHANNELS[substr($k, 3)] ?? $k,
            isset(self::SWITCHES[$k]) => self::SWITCHES[$k][1],
            default => ['name' => 'name', 'status' => 'status', 'price' => 'price', 'display_order' => 'order', 'high_speed_mb' => 'high-speed data',
                'unlimited_data' => 'unlimited data', 'talk_minutes' => 'minutes', 'unlimited_talk' => 'unlimited minutes', 'texts' => 'SMS',
                'unlimited_text' => 'unlimited SMS', 'account_type' => 'single / family', 'network' => 'network',
                'hotspot_mb' => 'hotspot', 't5_plan_code' => 'Telgoo5 code', 'portal_plan_id' => 'portal plan ID'][$k] ?? $k,
        };
    }
}

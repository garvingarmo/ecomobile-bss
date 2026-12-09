<?php

namespace App\Plans;

use App\Models\Plan;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Bulk edit on the Plans page (owner, Dec 9 2026): the same change to several plans at once. Every change goes through
 * PlanService, so each plan's history shows it with the reason, as a change made on its own page. Only what is asked
 * changes; everything left as "unchanged" stays as it is. preview() shows what would change, apply() does it.
 *
 * $in: status ('' = unchanged), channels_add[], channels_remove[], switch[field] ('' / '1' / '0'), hotspot ('' / none /
 * unlimited / mb + hotspot_mb), price_mode ('' / set / change) + price (dollars, may be negative for change) +
 * existing_lines (next_renewal / immediate).
 */
final class PlanBulk
{
    public const SWITCHES = ['allow_new' => 'Sold for new numbers', 'allow_port_in' => 'Sold for port-ins', 'esim_allowed' => 'eSIM allowed',
        'physical_allowed' => 'Physical SIM allowed', 'in_activation_wizard' => 'Shown in the activation wizard',
        'autopay_allowed' => 'Autopay allowed', 'auto_renew_allowed' => 'Auto-renew allowed'];

    public function __construct(private readonly PlanService $plans, private readonly PlanPricing $pricing) {}

    /** @return list<array{plan: Plan, details: array<string, mixed>, price: ?int, status: ?string, lines: list<string>, problems: list<string>}> */
    public function preview(Collection $plans, array $in): array
    {
        return $plans->map(fn (Plan $p) => $this->one($p, $in))->values()->all();
    }

    /** @return array{changed: int, failed: list<string>} */
    public function apply(Collection $plans, array $in, string $by, string $reason): array
    {
        $changed = 0;
        $failed = [];
        foreach ($this->preview($plans, $in) as $r) {
            if ($r['problems'] !== []) {
                $failed[] = $r['plan']->code.': '.implode(' ', $r['problems']);

                continue;
            }
            if ($r['lines'] === []) {
                continue;
            }
            try {
                \Illuminate\Support\Facades\DB::transaction(function () use ($r, $in, $by, $reason) {
                    $plan = $r['plan'];
                    if ($r['details'] !== []) {
                        $this->plans->update($plan, $r['details'], $by, $reason);
                    }
                    if ($r['price'] !== null) {
                        $now = $this->pricing->current($plan);
                        $this->plans->setPrice($plan, ['price' => $r['price'], 'activation_fee' => $now['activation_fee'] ?? 0, 'sim_fee' => $now['sim_fee'] ?? 0],
                            null, ($in['existing_lines'] ?? 'next_renewal') === 'immediate' ? 'immediate' : 'next_renewal', $by, $reason);
                    }
                    if ($r['status'] !== null) {
                        $this->plans->setStatus($plan->fresh(), $r['status'], $by, $reason);
                    }
                });
                $changed++;
            } catch (Throwable $e) {
                $failed[] = $r['plan']->code.': '.$e->getMessage();
            }
        }

        return ['changed' => $changed, 'failed' => $failed];
    }

    private function one(Plan $p, array $in): array
    {
        $details = [];
        $lines = [];
        $problems = [];

        $channels = array_values((array) $p->channels);
        $new = array_values(array_unique(array_diff(array_merge($channels, array_intersect((array) ($in['channels_add'] ?? []), array_keys(Plan::CHANNELS))),
            (array) ($in['channels_remove'] ?? []))));
        $sorted = fn (array $a) => collect($a)->sort()->values()->all();
        if ($sorted($new) !== $sorted($channels)) {
            $details['channels'] = $new;
            $lines[] = 'Sold in: '.(implode(', ', array_map(fn ($c) => Plan::CHANNELS[$c] ?? $c, $new)) ?: 'nowhere');
        }
        foreach (self::SWITCHES as $f => $label) {
            $v = (string) (($in['switch'] ?? [])[$f] ?? '');
            if ($v !== '' && (bool) $p->$f !== ($v === '1')) {
                $details[$f] = $v === '1';
                $lines[] = $label.': '.($v === '1' ? 'yes' : 'no');
            }
        }
        $hs = (string) ($in['hotspot'] ?? '');
        if ($hs !== '') {
            $mb = match ($hs) { 'none' => 0, 'unlimited' => null, default => max(0, (int) ($in['hotspot_mb'] ?? 0)) };
            if ($p->hotspot_mb !== $mb) {
                $details['hotspot_mb'] = $mb;
                $lines[] = 'Hotspot: '.($mb === null ? 'not limited' : ($mb === 0 ? 'none' : number_format($mb).' MB'));
            }
        }

        $price = null;
        $mode = (string) ($in['price_mode'] ?? '');
        if ($mode !== '') {
            $now = $this->pricing->current($p)['price'] ?? null;
            $cents = (int) round(((float) ($in['price'] ?? 0)) * 100);
            $target = $mode === 'set' ? $cents : ($now === null ? null : $now + $cents);
            if ($target === null) {
                $problems[] = 'It has no price to change.';
            } elseif ($target < 0) {
                $problems[] = 'The price would go below $0.';
            } elseif ($target !== $now) {
                $price = $target;
                $lines[] = 'Price: '.($now === null ? '–' : '$'.number_format($now / 100, 2)).' → $'.number_format($target / 100, 2)
                    .(($in['existing_lines'] ?? 'next_renewal') === 'immediate' ? ' (existing lines at once)' : ' (existing lines at their next renewal)');
            }
        }

        $status = in_array($in['status'] ?? '', Plan::STATUSES, true) && $in['status'] !== $p->status ? $in['status'] : null;
        if ($status !== null) {
            $lines[] = 'Status: '.$p->status.' → '.$status;
            if ($status === 'active') {
                // ready to sell, with the other changes in place (checked on a copy; nothing saved)
                $copy = $p->replicate()->forceFill($details);
                $copy->id = $p->id;
                $copy->setRelations($p->getRelations());
                $problems = array_merge($problems, $this->plans->problems($copy));
            }
        }

        return ['plan' => $p, 'details' => $details, 'price' => $price, 'status' => $status, 'lines' => $lines, 'problems' => $problems];
    }
}

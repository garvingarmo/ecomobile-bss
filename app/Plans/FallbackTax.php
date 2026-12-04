<?php

namespace App\Plans;

use App\Models\Plan;
use App\Models\TaxRule;

/**
 * Taxes from the manual tax rules: used only when the tax service cannot answer (owner, Dec 4 2026).
 * A rate rule is a percentage of what it is charged on (rounded half up to the cent); an amount rule is a fixed amount
 * per charge.
 */
class FallbackTax
{
    /**
     * @param  array{plan_price?: int, activation_fee?: int}  $amounts  cents
     * @return array{lines: list<array{name: string, level: string, cents: int}>, total: int}
     */
    public function calculate(Plan $plan, string $state, array $amounts, ?\DateTimeInterface $at = null): array
    {
        $at ??= now();
        $state = strtoupper($state);
        $rules = TaxRule::where('active', true)->where('effective_from', '<=', $at)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', $at))
            ->orderBy('level')->orderBy('id')->get();

        $lines = [];
        foreach ($rules as $r) {
            if ($r->states !== null && ! in_array($state, $r->states, true)) {
                continue;
            }
            if ($r->plan_ids !== null && ! in_array($plan->id, $r->plan_ids, true)) {
                continue;
            }

            $base = match ($r->charged_on) {
                'plan_price' => $amounts['plan_price'] ?? 0,
                'activation_fee' => $amounts['activation_fee'] ?? 0,
                default => array_sum($amounts),
            };
            if ($base <= 0) {
                continue;
            }

            $cents = $r->amount_cents !== null ? $r->amount_cents : intdiv($base * $r->rate_ppm + 500000, 1000000);
            $lines[] = ['name' => $r->name, 'level' => $r->level, 'cents' => $cents];
        }

        return ['lines' => $lines, 'total' => array_sum(array_column($lines, 'cents'))];
    }
}

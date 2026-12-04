<?php

namespace App\Plans;

use App\Models\Plan;
use App\Models\PlanPrice;
use App\Models\PlanStatePrice;

/**
 * The price of a plan at a moment, in a state, for an account size. Money in cents.
 * State prices replace the plan price (and fees when set) in that state for their period.
 */
class PlanPricing
{
    /** @return array{price: int, activation_fee: int, sim_fee: int, first_line: int, extra_line: int, source: string}|null */
    public function current(Plan $plan, ?string $state = null, ?\DateTimeInterface $at = null): ?array
    {
        $at ??= now();
        $row = PlanPrice::where('plan_id', $plan->id)->where('effective_from', '<=', $at)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', $at))
            ->orderByDesc('effective_from')->orderByDesc('id')->first();
        if ($row === null) {
            return null;
        }

        $price = [
            'price' => $row->price_cents,
            'activation_fee' => $row->activation_fee_cents,
            'sim_fee' => $row->sim_fee_cents,
            'first_line' => $row->first_line_cents ?? $row->price_cents,
            'extra_line' => $row->extra_line_cents ?? $row->first_line_cents ?? $row->price_cents,
            'source' => 'plan',
        ];

        if ($state !== null) {
            $sp = PlanStatePrice::where('plan_id', $plan->id)->where('state', strtoupper($state))->where('effective_from', '<=', $at)
                ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', $at))
                ->orderByDesc('effective_from')->orderByDesc('id')->first();
            if ($sp !== null) {
                $price = [
                    'price' => $sp->price_cents,
                    'activation_fee' => $sp->activation_fee_cents ?? $price['activation_fee'],
                    'sim_fee' => $sp->sim_fee_cents ?? $price['sim_fee'],
                    'first_line' => $sp->price_cents,
                    'extra_line' => $sp->price_cents,
                    'source' => 'state',
                ];
            }
        }

        return $price;
    }

    /**
     * Per-line prices for an account of N lines on this plan (family / multi-line): first line, then each extra line,
     * minus the multi-line discount for N lines.
     *
     * @return list<int>
     */
    public function lines(Plan $plan, int $lines, ?string $state = null, ?\DateTimeInterface $at = null): array
    {
        $p = $this->current($plan, $state, $at) ?? throw new \RuntimeException("Plan {$plan->code} has no price.");
        $discount = (int) $plan->lineDiscounts()->where('line_count', '<=', $lines)->reorder()->orderByDesc('line_count')->value('discount_cents');

        $out = [];
        for ($i = 1; $i <= max(1, $lines); $i++) {
            $out[] = max(0, ($i === 1 ? $p['first_line'] : $p['extra_line']) - ($lines > 1 ? $discount : 0));
        }

        return $out;
    }
}

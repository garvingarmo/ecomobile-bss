<?php

namespace App\Billing;

use App\Models\Customer;
use App\Models\Line;
use App\Models\Plan;
use App\Plans\FallbackTax;
use App\Plans\PlanPricing;

/**
 * What a line's plan period costs the account: the plan price in the service state, with the multi-line discount for
 * the number of lines on the account (first line, then extra lines), plus taxes when the plan shows prices plus tax.
 * An autopay renewal takes the plan's autopay discount (card) off the price before tax (owner, Dec 14 2026).
 */
final class RenewalPrice
{
    public function __construct(private readonly PlanPricing $pricing, private readonly FallbackTax $tax) {}

    /** @return array{price: int, tax: int, total: int, lines: int, position: int, discount: int} */
    public function forLine(Line $line, ?Plan $plan = null, bool $autopay = false): array
    {
        $plan ??= $line->plan;
        $customer = $line->customer;
        $ids = $customer ? $customer->liveLines()->pluck('id')->all() : [$line->id];
        if (! in_array($line->id, $ids, true)) {
            $ids[] = $line->id;
        }
        $pos = array_search($line->id, $ids, true);

        return $this->quote($plan, $this->state($customer, $line), count($ids), (int) $pos, $autopay ? (int) $plan->autopay_discount_card_cents : 0);
    }

    /**
     * Whether the line's renewal is an autopay renewal (and so takes the plan's autopay discount): an account the BSS
     * runs, autopay on, a card autopay can charge, a plan that allows autopay, the same plan renewed.
     */
    public static function autopays(Line $line, ?Plan $plan = null): bool
    {
        $plan ??= $line->plan;
        $c = $line->customer;

        return $c && $c->autopay && $c->managed_by !== 'telgoo5' && $line->managed_by !== 'telgoo5' && $plan && $plan->id === $line->plan_id
            && $plan->autopay_allowed !== false && \App\Billing\Autopay::card($c) !== null;
    }

    /** A new line about to join an account with $existing lines (orders). */
    public function forNewLine(Plan $plan, ?Customer $customer, ?string $state, int $existing): array
    {
        return $this->quote($plan, $state ?? $customer?->state, $existing + 1, $existing);
    }

    /** @return array{price: int, tax: int, total: int, lines: int, position: int, discount: int} */
    public function quote(Plan $plan, ?string $state, int $lines, int $position, int $discount = 0): array
    {
        $prices = $this->pricing->lines($plan, max(1, $lines), $state);
        $full = (int) ($prices[min($position, count($prices) - 1)] ?? 0);
        $discount = max(0, min($discount, $full));
        $price = $full - $discount;
        $tax = 0;
        if ($plan->taxDisplay() !== 'included' && $state) {
            $tax = (int) $this->tax->calculate($plan, $state, ['plan_price' => $price])['total'];
        }

        return ['price' => $price, 'tax' => $tax, 'total' => $price + $tax, 'lines' => max(1, $lines), 'position' => $position, 'discount' => $discount];
    }

    private function state(?Customer $c, Line $line): ?string
    {
        return \App\Models\ServiceZip::where('zip', $line->zip)->value('state') ?? $c?->state;
    }
}

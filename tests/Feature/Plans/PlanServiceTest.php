<?php

namespace Tests\Feature\Plans;

use App\Models\PlanChange;
use App\Models\PlanPrice;
use App\Models\TaxRule;
use App\Plans\FallbackTax;
use App\Plans\PlanPricing;
use InvalidArgumentException;

class PlanServiceTest extends PlanTestCase
{
    public function test_a_new_price_ends_the_current_one_and_history_is_kept(): void
    {
        $plan = $this->plan();
        $pricing = app(PlanPricing::class);

        $this->svc->setPrice($plan, ['price' => 1000, 'activation_fee' => 500, 'sim_fee' => 200], null, 'next_renewal', 'Ana', 'launch');
        $this->assertSame(['price' => 1000, 'activation_fee' => 500, 'sim_fee' => 200, 'first_line' => 1000, 'extra_line' => 1000, 'source' => 'plan'], $pricing->current($plan));

        $this->travel(1)->hours();
        $this->svc->setPrice($plan, ['price' => 1200], now()->addDays(10), 'immediate', 'Ana', 'price rise');
        $this->assertSame(1000, $pricing->current($plan)['price']);                 // still today's price
        $this->assertSame(1200, $pricing->current($plan, null, now()->addDays(11))['price']);
        $this->assertSame(2, PlanPrice::count());
        $this->assertNotNull(PlanPrice::where('price_cents', 1000)->value('effective_to'));

        // A second scheduled change replaces the first scheduled one.
        $this->svc->setPrice($plan, ['price' => 1100], now()->addDays(5), 'next_renewal', 'Ana', 'changed mind');
        $this->assertSame(0, PlanPrice::where('price_cents', 1200)->count());
        $this->assertSame(1100, $pricing->current($plan, null, now()->addDays(20))['price']);

        $this->expectException(InvalidArgumentException::class);
        $this->svc->setPrice($plan, ['price' => 900], now()->subDay(), 'next_renewal', 'Ana', 'past');
    }

    public function test_state_price_replaces_the_price_in_that_state_only(): void
    {
        $plan = $this->plan();
        $pricing = app(PlanPricing::class);
        $this->svc->setPrice($plan, ['price' => 1000, 'activation_fee' => 500], null, 'next_renewal', 'Ana', 'launch');
        $this->svc->setStatePrice($plan, 'ny', ['price' => 1500], null, 'Ana', 'NY costs more');

        $ny = $pricing->current($plan, 'NY');
        $this->assertSame([1500, 500, 'state'], [$ny['price'], $ny['activation_fee'], $ny['source']]);
        $this->assertSame(1000, $pricing->current($plan, 'FL')['price']);

        $this->travel(1)->minutes();
        $this->svc->endStatePrice($plan, 'NY', 'Ana', 'back to normal');
        $this->travel(1)->minutes();
        $this->assertSame(1000, $pricing->current($plan, 'NY')['price']);
    }

    public function test_multi_line_prices_and_discounts(): void
    {
        $plan = $this->plan(['account_type' => 'family', 'max_lines' => 5]);
        $this->svc->setPrice($plan, ['price' => 3000, 'first_line' => 3000, 'extra_line' => 2000], null, 'next_renewal', 'Ana', 'family');
        $this->svc->setLineDiscounts($plan, [3 => 300, 5 => 500], 'Ana', 'more lines, cheaper');

        $pricing = app(PlanPricing::class);
        $this->assertSame([3000], $pricing->lines($plan, 1));
        $this->assertSame([3000, 2000], $pricing->lines($plan, 2));               // no discount for 2
        $this->assertSame([2700, 1700, 1700], $pricing->lines($plan, 3));
        $this->assertSame([2500, 1500, 1500, 1500, 1500], $pricing->lines($plan, 5));
    }

    public function test_fallback_tax_rules(): void
    {
        $plan = $this->plan();
        TaxRule::create(['name' => 'Federal USF', 'level' => 'federal', 'rate_ppm' => 30000, 'charged_on' => 'plan_price', 'effective_from' => now()->subDay()]);
        TaxRule::create(['name' => 'NJ sales tax', 'level' => 'state', 'states' => ['NJ'], 'rate_ppm' => 66250, 'charged_on' => 'all', 'effective_from' => now()->subDay()]);
        TaxRule::create(['name' => 'NY 911 surcharge', 'level' => 'state', 'states' => ['NY'], 'amount_cents' => 90, 'charged_on' => 'plan_price', 'effective_from' => now()->subDay()]);
        TaxRule::create(['name' => 'Old rule', 'level' => 'state', 'rate_ppm' => 999999, 'charged_on' => 'all', 'effective_from' => now()->subDay(), 'active' => false]);

        $tax = app(FallbackTax::class);
        $nj = $tax->calculate($plan, 'nj', ['plan_price' => 1000, 'activation_fee' => 500]);
        $this->assertSame([['Federal USF', 30], ['NJ sales tax', 99]], array_map(fn ($l) => [$l['name'], $l['cents']], $nj['lines']));   // 3% of $10; 6.625% of $15 = 99.375
        $this->assertSame(129, $nj['total']);

        $ny = $tax->calculate($plan, 'NY', ['plan_price' => 1000]);
        $this->assertSame(30 + 90, $ny['total']);
        $this->assertSame(30, $tax->calculate($plan, 'FL', ['plan_price' => 1000])['total']);
    }

    public function test_a_plan_cannot_be_sold_until_it_has_a_price_a_live_carrier_and_an_esim_route(): void
    {
        $plan = $this->plan();
        $this->assertContains('No price.', $this->svc->problems($plan));

        $this->svc->setPrice($plan, ['price' => 1000], null, 'next_renewal', 'Ana', 'p');
        $this->svc->addMapping($plan, $this->carrierPlan('pwg', 'X1', 'unconfirmed'), [], 'Ana', 'm');
        $problems = implode(' ', $this->svc->problems($plan->fresh()));
        $this->assertStringContainsString('X1 is unconfirmed', $problems);
        $this->assertStringContainsString('no carrier is the eSIM route', $problems);

        try {
            $this->svc->setStatus($plan, 'active', 'Ana', 'try');
            $this->fail('should refuse');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('Not ready to sell', $e->getMessage());
        }

        $this->svc->addMapping($plan, $this->carrierPlan('pwg', '1910'), ['esim_route' => true], 'Ana', 'm2');
        $this->assertSame([], $this->svc->problems($plan->fresh()));
        $this->svc->setStatus($plan, 'active', 'Ana', 'go');
        $this->assertSame('active', $plan->fresh()->status);
    }

    public function test_one_mapping_per_carrier_and_one_esim_route_per_network(): void
    {
        $plan = $this->plan();
        $a = $this->svc->addMapping($plan, $this->carrierPlan('pwg', 'A'), ['esim_route' => true], 'Ana', 'a');
        $this->travel(1)->minutes();
        $b = $this->svc->addMapping($plan, $this->carrierPlan('pwg', 'B'), ['esim_route' => true], 'Ana', 'b');
        $this->assertNotNull($a->fresh()->effective_to);

        $this->travel(1)->minutes();
        $c = $this->svc->addMapping($plan, $this->carrierPlan('321', 'S1'), ['esim_route' => true], 'Ana', 'eSIM moves to 321');
        $this->assertFalse($b->fresh()->esim_route);
        $this->assertTrue($c->fresh()->esim_route);
        $this->assertCount(2, $plan->activeMappings());

        $this->expectException(InvalidArgumentException::class);   // AT&T carrier on a T-Mobile plan
        $this->svc->addMapping($plan, $this->carrierPlan('bc', 'ATT1'), [], 'Ana', 'wrong network');
    }

    public function test_every_change_is_recorded_and_clone_copies_a_draft(): void
    {
        $plan = $this->sellable();
        $diff = $this->svc->update($plan, ['name' => '$10 Unlimited', 'max_lines' => 1], 'Ana', 'rename');
        $this->assertSame(['name' => ['$10 Plan', '$10 Unlimited']], $diff);

        $copy = $this->svc->clone($plan->fresh(), 'ECO-10B', 'Ana', 'variant');
        $this->assertSame(['draft', '$10 Unlimited', 1000], [$copy->status, $copy->name, app(PlanPricing::class)->current($copy)['price']]);
        $this->assertCount(1, $copy->activeMappings());
        $this->assertSame('not_published', $copy->activeMappings()->first()->publish_status);

        $whats = PlanChange::where('plan_id', $plan->id)->orderBy('id')->pluck('what')->all();
        $this->assertSame(['created', 'price', 'mapping', 'status', 'details', 'cloned'], $whats);
        $this->assertSame('rename', PlanChange::where('what', 'details')->value('reason'));
    }
}

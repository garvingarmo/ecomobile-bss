<?php

namespace Tests\Feature\Plans;

use App\Models\CarrierBillingCode;
use App\Models\CarrierPlan;
use App\Models\Plan;

class PlanFineTuneTest extends PlanTestCase
{
    public function test_warnings_when_the_plan_promises_more_than_the_carrier_gives(): void
    {
        $plan = $this->plan(['high_speed_mb' => 5120, 'data_mb' => 5120, 'hotspot_mb' => null, 'cycle_days' => 30, 'international' => true]);
        $cp = $this->carrierPlan('pwg', '511', 'live', ['unlimited_talk' => false, 'talk_minutes' => 20000, 'texts' => 500,
            'data_mb' => 30000, 'high_speed_mb' => 1024, 'hotspot_mb' => 0, 'validity_days' => 28, 'international' => false]);
        $this->svc->addMapping($plan, $cp, ['esim_route' => true], 't', 'map');

        $w = implode(' | ', $this->svc->warnings($plan->fresh()));
        $this->assertStringContainsString('5 GB high speed, but PWG 511 gives 1 GB', $w);
        $this->assertStringContainsString('30 days, but PWG 511 lasts 28 days', $w);
        $this->assertStringContainsString('Hotspot not limited, but PWG 511 blocks tethering', $w);
        $this->assertStringContainsString('International, but PWG 511 has no international', $w);
        $this->assertStringContainsString('Unlimited text, but PWG 511 gives 500 texts', $w);
        $this->assertStringNotContainsString('talk', strtolower($w));   // 20,000 minutes counts as unlimited
        $this->assertStringNotContainsString('in total', $w);           // 5 GB total is within 30,000 MB
    }

    public function test_a_pwg_plan_without_a_live_billing_code_cannot_be_sold(): void
    {
        $plan = $this->plan();
        $this->svc->setPrice($plan, ['price' => 1000], null, 'next_renewal', 't', 'p');
        $cp = $this->carrierPlan();
        $this->svc->addMapping($plan, $cp, ['esim_route' => true], 't', 'm');
        $this->assertSame([], $this->svc->problems($plan->fresh()));

        CarrierBillingCode::whereKey($cp->billing_code_id)->update(['status' => 'retired']);
        $this->assertStringContainsString('billing code G01POOL500 of plan 1910 is retired', implode(' ', $this->svc->problems($plan->fresh())));

        $cp->update(['billing_code_id' => null]);
        $this->assertStringContainsString('carrier plan 1910 has no billing code', implode(' ', $this->svc->problems($plan->fresh())));
    }

    public function test_data_is_entered_in_gb_or_mb(): void
    {
        $this->staff('admin');
        $form = ['code' => 'eco-5', 'internal_name' => '5 GB', 'name' => '5 GB plan', 'plan_type' => 'talk_text_data', 'service_type' => 'prepaid',
            'account_type' => 'single', 'group' => 'regular', 'display_order' => 1, 'max_lines' => 1, 'networks' => ['tmo'],
            'cycle_type' => 'days', 'cycle_days' => 30, 'states_mode' => 'all', 'channels' => ['portal'], 'advance_months_max' => 1, 'advance_discount_pct' => 0,
            'unlimited_talk' => 1, 'unlimited_text' => 1, 'high_speed_amount' => '5', 'high_speed_unit' => 'GB', 'data_amount' => '', 'data_unit' => 'GB',
            'hotspot_amount' => '0', 'hotspot_unit' => 'GB', 'reason' => 'new plan'];
        $this->post('/plans', $form)->assertRedirect('/plans/ECO-5');
        $p = Plan::where('code', 'ECO-5')->sole();
        $this->assertSame([5120, 5120, 0], [$p->high_speed_mb, $p->data_mb, $p->hotspot_mb]);   // empty total = high speed; 0 = no hotspot

        $this->post('/plans/ECO-5', array_diff_key(['data_amount' => '30000', 'data_unit' => 'MB', 'hotspot_amount' => '', 'reason' => 'pwg total'] + $form, ['code' => 1]))->assertRedirect();
        $p->refresh();
        $this->assertSame([5120, 30000, null], [$p->high_speed_mb, $p->data_mb, $p->hotspot_mb]);
        $this->get('/plans/ECO-5/edit')->assertSee('value="5"', false)->assertSee('value="30000"', false);
    }

    public function test_plan_page_shows_the_preview_wholesale_and_margin(): void
    {
        $plan = $this->sellable(['badge' => 'Most popular', 'description' => 'Great value.']);
        $this->staff('csr');
        $this->get('/plans/'.$plan->code)->assertOk()
            ->assertSee('How dealers and customers see it')->assertSee('Most popular')->assertSee('Great value.')
            ->assertSee('No wholesale cost');
        CarrierBillingCode::query()->first()->setCost(300, now()->toDateString(), 't');
        $this->get('/plans/'.$plan->code)->assertSee('$3.00 wholesale')->assertSee('$7.00 a month before tax and fees');
    }

    public function test_list_filters_and_compare(): void
    {
        $a = $this->sellable();
        $b = $this->plan(['code' => 'ECO-321', 'name' => 'Plan on 321']);
        $this->svc->addMapping($b, $this->carrierPlan('321', 'S1'), [], 't', 'm');
        $this->staff('csr');

        $this->get('/plans?carrier=pwg')->assertOk()->assertSee($a->name)->assertDontSee('Plan on 321');
        $this->get('/plans?carrier=321')->assertSee('Plan on 321')->assertDontSee($a->name);
        $this->get('/plans?channel=myaccount')->assertSee('No plans match these filters');

        $this->get('/plans/compare?codes[]='.$a->code)->assertRedirect('/plans');
        $this->get('/plans/compare?codes[]='.$a->code.'&codes[]=ECO-321')->assertOk()
            ->assertSee('Side by side')->assertSee('Plan on 321')->assertSee('PWG 1910 (G01POOL500)')->assertSee('As customers see them');
    }

    public function test_the_api_carries_the_allowance_in_words(): void
    {
        $this->sellable(['high_speed_mb' => 1024, 'data_mb' => 30000, 'after_high_speed' => '128 kbps']);
        $plan = Plan::sole();
        $this->assertSame('Unlimited talk and text · 1 GB high speed, then 128 kbps', app(\App\Plans\PlanCatalog::class)->present($plan)['summary']);
    }
}

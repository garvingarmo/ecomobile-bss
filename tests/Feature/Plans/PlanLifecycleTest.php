<?php

namespace Tests\Feature\Plans;

use App\Models\Plan;
use App\Support\Settings;

class PlanLifecycleTest extends PlanTestCase
{
    public function test_a_plan_uses_the_defaults_unless_it_sets_its_own(): void
    {
        $plan = $this->sellable();
        $this->assertSame([5, 30, 0], array_column($plan->lifecycle(), 'value'));
        $this->assertSame([false, false, false], array_column($plan->lifecycle(), 'own'));

        Settings::set('plans.grace_days', 7, 't', 'company change');
        $this->assertSame(7, $plan->fresh()->lifecycle()['grace_days']['value']);   // follows the default

        $this->staff('admin');
        $edit = ['internal_name' => 'x', 'name' => $plan->name, 'plan_type' => 'talk_text_data', 'service_type' => 'prepaid', 'account_type' => 'single',
            'group' => 'regular', 'display_order' => 10, 'max_lines' => 1, 'networks' => ['tmo'], 'cycle_type' => 'days', 'cycle_days' => 30,
            'states_mode' => 'all', 'channels' => ['portal'], 'esim_allowed' => 1, 'physical_allowed' => 1, 'advance_months_max' => 1, 'advance_discount_pct' => 0,
            'grace_days' => '2', 'number_retention_days' => '', 'reactivation_fee' => '5.00', 'reason' => 'visitor rules'];
        $this->post('/plans/'.$plan->code, $edit)->assertRedirect();
        $plan->refresh();
        $this->assertSame([2, 30, 500], array_column($plan->lifecycle(), 'value'));
        $this->assertSame([true, false, true], array_column($plan->lifecycle(), 'own'));

        $this->get('/plans/'.$plan->code)->assertOk()->assertSee('When it is not renewed')->assertSee('2 days grace')
            ->assertSee('line suspended, a top-up brings it back (this plan)')->assertSee('fee $5.00')->assertSee('This plan has its own values');
        $this->get('/plans/'.$plan->code.'/edit')->assertSee('value="5.00"', false)->assertSee('Default (30)');

        $this->post('/plans/'.$plan->code, ['grace_days' => '', 'reactivation_fee' => '', 'reason' => 'back to defaults'] + $edit)->assertRedirect();
        $this->assertSame([7, 30, 0], array_column($plan->fresh()->lifecycle(), 'value'));
        $this->assertSame(['grace_days' => 7, 'number_retention_days' => 30, 'reactivation_fee_cents' => 0],
            app(\App\Plans\PlanCatalog::class)->present(Plan::sole())['when_not_renewed']);
    }

    public function test_a_postpaid_plan_uses_the_postpaid_defaults(): void
    {
        $plan = $this->plan(['code' => 'POST-1', 'service_type' => 'postpaid']);
        Settings::set('plans.postpaid.grace_days', 10, 't', 'postpaid rule');
        $life = $plan->lifecycle();
        $this->assertSame([10, 30, 0, 30], [$life['grace_days']['value'], $life['number_retention_days']['value'], $life['reactivation_fee_cents']['value'], $life['suspended_days']['value']]);
        $this->staff('csr');
        Settings::set('plans.postpaid.tax_display', 'included', 't', 'postpaid tax included');
        $this->assertSame(['included', 'added'], [$plan->fresh()->taxDisplay(), $this->plan(['code' => 'PRE-1'])->taxDisplay()]);
        $this->get('/plans/POST-1')->assertOk()->assertSee('tax included')->assertSee('When the bill is not paid')->assertSee('10 days grace')->assertSee('line keeps working');
    }
}

<?php

namespace Tests\Feature\Carriers;

use App\Models\CarrierPlan;
use Tests\Feature\Staff\StaffTestCase;

/** PWG's own plan format (owner's video of PWG's "Create plan", Dec 4 2026). Example: Plan 511 from the owner's screenshot. */
class PwgPlanFormatTest extends StaffTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('carriers:setup', ['--apply' => true]);
        $this->artisan('billing-codes:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-billing-codes.json'), '--apply' => true]);
    }

    private function plan511(array $over = []): array
    {
        return ['v' => array_replace([
            'plan_id' => '511', 'name' => '1GB-Talk Text Data (30 Day)', 'description' => '1GB-Talk Text Data (30 Day)',
            'product_type' => 'service_plan', 'billing_code' => 'M05825POOL', 'retail_price' => '11.00', 'tax_included' => '1',
            'activation_rule' => 'pending_activation',
            'voice' => '20000', 'voice_type' => 'separate', 'sms' => '20000', 'sms_type' => 'separate', 'data' => '30000', 'data_type' => 'separate',
            'expiration' => 'fixed', 'expiration_days' => '30', 'rollover' => '0',
            'throttles' => [['speed' => '128kbps', 'threshold' => '1024'], ['speed' => '', 'threshold' => '']],
            'three_way_calling' => '1', 'voicemail' => '1', 'wifi_calling' => '1', 'block_tethering' => '1', 'visual_voicemail' => '1',
            'call_forwarding' => '1', 'international_long_distance' => '1', 'international_distance' => 'All Countries', 'web_shield' => 'none',
        ], $over), 'status' => 'unconfirmed', 'esim_allowed' => '1', 'byod_allowed' => '1'];
    }

    public function test_pwg_plan_form_shows_pwgs_fields_and_options(): void
    {
        $this->staff('admin');
        $this->get('/carriers/pwg/plans/new')->assertOk()
            ->assertDontSee('Billing rate plan')->assertSee('M05825POOL · MRC $8.25 · $8.25')->assertSee('Master 2nd Priority')->assertSee('Pending Activation')
            ->assertSee('Ratio Bucket')->assertSee('Calendar')->assertSee('128 Kbps')->assertSee('5 Mbps')
            ->assertSee('Video compression')->assertSee('International roaming')->assertSee('Web shield');
    }

    public function test_plan_511_is_kept_as_pwg_gives_it_and_translated_to_the_standard_columns(): void
    {
        $this->staff('admin');
        $r = $this->post('/carriers/pwg/plans', $this->plan511());
        $plan = CarrierPlan::sole();
        $r->assertRedirect("/carriers/pwg/plans/{$plan->id}");

        $this->assertSame(['511', '1GB-Talk Text Data (30 Day)', 30000, 1024, 20000, 20000, 30, 0, true, 'reset', true],
            [$plan->code, $plan->name, $plan->data_mb, $plan->high_speed_mb, $plan->talk_minutes, $plan->texts, $plan->validity_days,
                $plan->hotspot_mb, $plan->international, $plan->balances_at_renewal, $plan->carrier_enforces_expiry]);

        $this->assertSame('M05825POOL', $plan->billingCode->code);
        $this->assertSame('pwg-1', $plan->raw['format']);
        $v = $plan->raw['values'];
        $this->assertSame([['speed' => '128kbps', 'threshold' => 1024]], $v['throttles']);   // the empty row is dropped
        $this->assertSame(['11.00', true, false], [$v['retail_price'], $v['tax_included'], $v['video_compression']]);
        $this->assertArrayNotHasKey('billing_rate_plan', $v);

        $this->get("/carriers/pwg/plans/{$plan->id}")->assertOk()->assertSee('How the BSS reads it')->assertSee('1,024 MB')
            ->assertSee('the lowest throttle threshold')->assertSee('All Countries')->assertDontSee('Billing rate plan')->assertSee('M05825POOL (MRC $8.25, $8.25 a month)');
        $this->get('/carriers/pwg/plans')->assertSee('511')->assertSee('30,000 MB');
    }

    public function test_editing_keeps_the_same_plan_and_rollover_without_throttle(): void
    {
        $this->staff('admin');
        $this->post('/carriers/pwg/plans', $this->plan511());
        $plan = CarrierPlan::sole();
        $this->post("/carriers/pwg/plans/{$plan->id}", $this->plan511(['rollover' => '1', 'rollover_days' => '30', 'throttles' => [], 'block_tethering' => '0']))
            ->assertRedirect();
        $plan->refresh();
        $this->assertSame(1, CarrierPlan::count());
        $this->assertSame(['carry_over', null, null], [$plan->balances_at_renewal, $plan->high_speed_mb, $plan->hotspot_mb]);
    }

    public function test_pwgs_options_and_required_fields_are_checked(): void
    {
        $this->staff('admin');
        $this->post('/carriers/pwg/plans', $this->plan511(['web_shield' => 'extreme', 'voice' => '', 'throttles' => [['speed' => '100mbps', 'threshold' => '5']]]))
            ->assertSessionHasErrors(['v.web_shield', 'v.voice', 'v.throttles.0.speed']);
        $this->post('/carriers/pwg/plans', $this->plan511(['billing_code' => '']))->assertSessionHasErrors('v.billing_code');
        $this->post('/carriers/pwg/plans', $this->plan511(['billing_code' => 'NOPE']))->assertSessionHasErrors('v.billing_code');
        $this->post('/carriers/pwg/plans', $this->plan511());
        $this->post('/carriers/pwg/plans', $this->plan511())->assertSessionHasErrors('v.plan_id');
        $this->assertSame(1, CarrierPlan::count());
    }

    public function test_csr_cannot_open_the_form(): void
    {
        $this->staff('csr');
        $this->get('/carriers/pwg/plans/new')->assertForbidden();
    }
}

<?php

namespace Tests\Feature\Carriers;

use App\Models\Carrier;
use App\Models\CarrierFunction;
use App\Models\CarrierPlan;
use Tests\Feature\Staff\StaffTestCase;

class CarrierPagesTest extends StaffTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('carriers:setup', ['--apply' => true]);
    }

    public function test_setup_is_a_dry_run_without_apply_and_never_overwrites(): void
    {
        $this->assertSame(5, Carrier::count());
        $this->assertSame(140, CarrierFunction::count());   // 5 carriers × 28 functions
        $telispire = Carrier::where('code', 'telispire')->sole();   // Verizon (Dec 6 2026): onboarding, nothing switched on
        $this->assertSame(['onboarding', ['vzw']], [$telispire->status, $telispire->networks]);
        $this->assertSame(0, CarrierFunction::where('carrier_id', $telispire->id)->where('enabled', true)->count());
        $apex = Carrier::where('code', 'apex')->sole();     // AT&T APEX (decision 43): onboarding, nothing switched on
        $this->assertSame(['AT&T APEX', 'onboarding', ['att'], 'bss'], [$apex->name, $apex->status, $apex->networks, $apex->handled_by]);
        $this->assertSame(0, CarrierFunction::where('carrier_id', $apex->id)->where('enabled', true)->count());
        $this->assertSame('service-activation (async: poll by id)', CarrierFunction::where('carrier_id', $apex->id)->where('function', 'activate')->value('carrier_call'));
        $this->assertSame(['live', 'uat'], $apex->environments()->orderBy('name')->pluck('name')->all());
        $pwg = Carrier::where('code', 'pwg')->first();
        $this->assertSame('live', $pwg->status);
        $this->assertTrue((bool) CarrierFunction::where('carrier_id', $pwg->id)->where('function', 'sim_status')->value('enabled'));

        $pwg->update(['status' => 'paused']);
        $this->artisan('carriers:setup', ['--apply' => true])->expectsOutputToContain('exists, left as is');
        $this->assertSame('paused', $pwg->fresh()->status);

        Carrier::query()->delete();
        $this->artisan('carriers:setup')->expectsOutputToContain('DRY RUN');
        $this->assertSame(0, Carrier::count());
    }

    public function test_pages_open_and_csr_cannot_change(): void
    {
        $this->staff('csr');
        $this->get('/carriers')->assertOk()->assertSee('PWG')->assertSee('321 Communications');
        $this->get('/carriers/pwg')->assertOk()->assertSee('QuerySIM')->assertDontSee('Change status');
        $this->get('/carriers/pwg/plans')->assertOk();
        $this->get('/queue')->assertOk();
        $this->post('/carriers/pwg/status', ['status' => 'paused', 'reason' => 'testing it'])->assertForbidden();
    }

    public function test_admin_changes_status_settings_and_functions(): void
    {
        $this->staff('admin');

        $this->post('/carriers/321/status', ['status' => 'live', 'reason' => 'go-live day'])->assertRedirect();
        $this->assertSame('live', Carrier::where('code', '321')->value('status'));

        $settings = Carrier::DEFAULT_SETTINGS;
        $settings['rate_per_second'] = 3;
        $this->post('/carriers/321/settings', $settings + ['notes' => 'n'])->assertRedirect();
        $this->assertSame(3, Carrier::where('code', '321')->first()->setting('rate_per_second'));

        $this->post('/carriers/321/functions/activate', ['enabled' => 1])->assertRedirect();
        $this->assertTrue((bool) CarrierFunction::where('function', 'activate')->whereIn('carrier_id', Carrier::where('code', '321')->pluck('id'))->value('enabled'));
    }

    public function test_admin_adds_a_carrier_plan_with_cost_history_and_a_feature(): void
    {
        $this->staff('admin');

        $this->post('/carriers/321/plans', ['code' => '1910', 'name' => 'Unlimited 5GB', 'status' => 'unconfirmed',
            'data_mb' => 102400, 'high_speed_mb' => 5120, 'validity_days' => 30, 'unlimited_talk' => 1, 'esim_allowed' => 1])
            ->assertRedirect('/carriers/321/plans');
        $plan = CarrierPlan::sole();
        $this->assertTrue($plan->unlimited_talk);

        $this->post("/carriers/321/plans/{$plan->id}/cost", ['monthly' => '7.50', 'effective_from' => '2026-12-01'])->assertRedirect();
        $this->post("/carriers/321/plans/{$plan->id}/cost", ['monthly' => '7.00', 'effective_from' => '2027-01-01'])->assertRedirect();
        $this->assertSame(750, $plan->costOn('2026-12-15'));
        $this->assertSame(700, $plan->costOn('2027-02-01'));
        $this->assertSame('2026-12-31', $plan->costs()->get()->last()->effective_to->toDateString());

        $this->get('/carriers/321/plans')->assertSee('1910')->assertSee('$7.50');

        $this->post('/carriers/321/features', ['code' => 'WFC', 'name' => 'Wi-Fi Calling', 'kind' => 'wifi_calling', 'status' => 'live', 'needs_e911' => 1, 'order_rule' => 'off, then on'])
            ->assertRedirect();
        $this->get('/carriers/321/plans')->assertSee('Wi-Fi Calling')->assertSee('E911 address');

        // Codes are unique per carrier.
        $this->post('/carriers/321/plans', ['code' => '1910', 'name' => 'dup', 'status' => 'live'])->assertSessionHasErrors('code');
    }

    public function test_queue_page_and_staff_actions(): void
    {
        Carrier::where('code', '321')->update(['status' => 'live']);
        CarrierFunction::where('function', 'activate')->update(['enabled' => true]);
        $r = app(\App\Carriers\RequestQueue::class)->submit('321', 'activate', ['iccid' => '8901260000000009999', 'zip' => '32225', 'plan_code' => 'P'], 'test');

        $this->staff('csr');
        $this->get('/queue')->assertOk()->assertSee('unclear');
        $this->get("/queue/{$r->uuid}")->assertOk()->assertDontSee('It happened: mark done');
        $this->post("/queue/{$r->uuid}", ['action' => 'done', 'reason' => 'checked it'])->assertForbidden();

        $this->staff('admin');
        $this->get("/queue/{$r->uuid}")->assertSee('It happened: mark done');
        $this->post("/queue/{$r->uuid}", ['action' => 'done', 'reason' => 'checked at the carrier'])->assertRedirect();
        $this->assertSame('done', $r->fresh()->status);
    }
}

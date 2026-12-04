<?php

namespace Tests\Feature\Plans;

use App\Channels\Signature;
use App\Models\Channel;
use App\Models\Plan;
use App\Models\PlanCarrierMapping;
use App\Models\PlanPrice;
use App\Plans\PlanPricing;

class PlansLoadTest extends PlanTestCase
{
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('billing-codes:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-billing-codes.json'), '--apply' => true]);
        $this->artisan('carrier-plans:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-plans.json'), '--apply' => true]);
        $this->file = base_path('database/data/ecomobile-plans.json');
    }

    public function test_the_10_dollar_plan_loads_active_on_pwg_511_after_a_dry_run(): void
    {
        $this->artisan('plans:load', ['file' => $this->file])->expectsOutputToContain('DRY RUN')->assertSuccessful();
        $this->assertSame(0, Plan::count());

        $this->artisan('plans:load', ['file' => $this->file, '--apply' => true])->assertSuccessful();
        $plan = Plan::where('code', 'ECO-1GB')->sole();
        $this->assertSame(['active', true, true, 1024, 30000], [$plan->status, $plan->unlimited_talk, $plan->unlimited_text, $plan->high_speed_mb, $plan->data_mb]);
        $this->assertSame(1000, app(PlanPricing::class)->current($plan)['price']);
        $this->assertSame(0, $plan->hotspot_mb);
        $this->assertSame([], app(\App\Plans\PlanService::class)->warnings($plan));   // no hotspot, as PWG 511
        $m = $plan->activeMappings()->sole();
        $this->assertSame(['511', true, 'G01POOL500'], [$m->carrierPlan->code, (bool) $m->esim_route, $m->carrierPlan->billingCode->code]);

        // Loading again changes nothing.
        $this->artisan('plans:load', ['file' => $this->file, '--apply' => true])->expectsOutputToContain('(unchanged)')->assertSuccessful();
        $this->assertSame([1, 1, 1], [Plan::count(), PlanPrice::count(), PlanCarrierMapping::count()]);
    }

    public function test_the_api_shows_the_plan_without_carrier_details(): void
    {
        $this->artisan('plans:load', ['file' => $this->file, '--apply' => true]);
        Channel::create(['code' => 'portal', 'name' => 'Dealer portal', 'key_id' => 'bss_test', 'secret' => 's']);
        $ts = (string) time();
        $body = $this->withHeaders(['Accept' => 'application/json', 'X-Key-Id' => 'bss_test', 'X-Timestamp' => $ts,
            'X-Signature' => Signature::make('s', $ts, 'GET', '/api/v1/plans', '')])->get('/api/v1/plans')->assertOk()->getContent();
        $this->assertStringContainsString('ECO-1GB', $body);
        foreach (['telgoo', 'pwg', '511', 'G01POOL'] as $hidden) {
            $this->assertStringNotContainsStringIgnoringCase($hidden, $body);
        }
    }

    public function test_a_plan_on_an_unknown_carrier_plan_is_refused_and_nothing_saved(): void
    {
        $json = json_decode(file_get_contents($this->file), true);
        $json['plans'][0]['mappings'][0]['carrier_plan'] = '4242';
        $path = tempnam(sys_get_temp_dir(), 'eco');
        file_put_contents($path, json_encode($json));
        $this->artisan('plans:load', ['file' => $path, '--apply' => true])->expectsOutputToContain('Unknown carrier plan pwg 4242')->assertFailed();
        $this->assertSame(0, Plan::count());
    }
}

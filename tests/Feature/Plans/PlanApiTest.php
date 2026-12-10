<?php

namespace Tests\Feature\Plans;

use App\Channels\Signature;
use App\Models\Channel;
use App\Models\ServiceZip;

class PlanApiTest extends PlanTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Channel::create(['code' => 'portal', 'name' => 'Dealer portal', 'key_id' => 'bss_test', 'secret' => 's']);
        ServiceZip::create(['zip' => '32225', 'state' => 'FL', 'city' => 'Jacksonville', 'active' => true]);
        ServiceZip::create(['zip' => '10001', 'state' => 'NY', 'city' => 'New York', 'active' => true]);
        ServiceZip::create(['zip' => '99999', 'state' => 'AK', 'active' => false]);
    }

    private function api(string $query = ''): \Illuminate\Testing\TestResponse
    {
        $path = '/api/v1/plans'.($query ? "?{$query}" : '');
        $ts = (string) time();

        return $this->withHeaders(['Accept' => 'application/json', 'X-Key-Id' => 'bss_test', 'X-Timestamp' => $ts,
            'X-Signature' => Signature::make('s', $ts, 'GET', $path, '')])->get($path);
    }

    private function codes(\Illuminate\Testing\TestResponse $r): array
    {
        $this->assertIsArray($r->json('plans'), $r->getContent());
        return array_column($r->json('plans'), 'code');
    }

    public function test_only_active_plans_for_the_channel_with_prices_and_no_carrier_names(): void
    {
        $this->sellable();
        $this->sellable(['code' => 'WEB-ONLY', 'channels' => ['myaccount']]);
        $this->plan(['code' => 'DRAFT-1']);

        $r = $this->api()->assertOk();
        $this->assertSame(['ECO-10'], $this->codes($r));
        $p = $r->json('plans.0');
        $this->assertSame(1000, $p['price_cents']['price']);
        $this->assertSame(500, $p['price_cents']['activation_fee']);
        $this->assertSame('30_days', $p['cycle']);
        $body = strtolower($r->getContent());
        foreach (['pwg', '321', 'blueconnects', 'telgoo5'] as $name) {
            $this->assertStringNotContainsString($name, $body);
        }
    }

    public function test_physical_sim_sees_only_its_carriers_plans_and_esim_needs_a_route(): void
    {
        $this->sellable();                                         // PWG, eSIM route
        $plan321 = $this->plan(['code' => 'ECO-321']);
        $this->svc->setPrice($plan321, ['price' => 1500], null, 'next_renewal', 't', 'p');
        $this->svc->addMapping($plan321, $this->carrierPlan('321', 'S1'), [], 't', 'm');   // no eSIM route
        $plan321->update(['esim_allowed' => false]);
        $this->svc->setStatus($plan321, 'active', 't', 'go');

        $this->assertSame(['ECO-10'], $this->codes($this->api('sim=physical&carrier=pwg')));
        $this->assertSame(['ECO-321'], $this->codes($this->api('sim=physical&carrier=321')));
        $this->assertSame(['ECO-10'], $this->codes($this->api('sim=esim')));
        $this->api('carrier=nope')->assertStatus(422)->assertJson(['error' => 'unknown_sim_source']);
    }

    public function test_zip_gives_the_state_and_its_price_and_must_be_in_the_service_area(): void
    {
        $plan = $this->sellable(['states' => ['FL', 'NY']]);
        $this->svc->setStatePrice($plan, 'NY', ['price' => 1500], null, 't', 'NY price');

        $this->assertSame(1500, $this->api('zip=10001')->json('plans.0.price_cents.price'));
        $this->assertSame(1000, $this->api('zip=32225')->json('plans.0.price_cents.price'));
        $this->api('zip=99999&network=tmo')->assertStatus(422)->assertJson(['error' => 'outside_service_area']);
        // the service area is the T-Mobile footprint: outside it, T-Mobile-only plans are left out, other networks stay
        $this->assertSame([], $this->api('zip=99999')->assertOk()->json('plans'));
        $plan->update(['networks' => ['tmo', 'att'], 'states' => ['FL', 'NY', 'AK']]);
        $this->assertSame($plan->code, $this->api('zip=99999&network=att')->assertOk()->json('plans.0.code'));
        $this->api('zip=12345&network=tmo')->assertStatus(422);   // not listed at all
        $this->assertSame([], $this->api('state=TX')->json('plans'));
    }

    public function test_one_plan(): void
    {
        $this->sellable();
        $path = '/api/v1/plans/ECO-10';
        $ts = (string) time();
        $this->withHeaders(['Accept' => 'application/json', 'X-Key-Id' => 'bss_test', 'X-Timestamp' => $ts,
            'X-Signature' => Signature::make('s', $ts, 'GET', $path, '')])->get($path)->assertOk()->assertJson(['code' => 'ECO-10', 'name' => '$10 Plan']);
    }
}

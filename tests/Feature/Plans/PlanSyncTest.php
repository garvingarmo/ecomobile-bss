<?php

namespace Tests\Feature\Plans;

use App\Channels\Signature;
use App\Models\Channel;
use App\Models\Plan;
use App\Models\ServiceZip;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Staff\StaffTestCase;

/** The BSS as the one place for plans (owner, Dec 9 2026): the apps' sync, Telgoo5-only plans, the Telgoo5 comparison. */
class PlanSyncTest extends StaffTestCase
{
    private int $tick = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Channel::create(['code' => 'portal', 'name' => 'Dealer portal', 'key_id' => 'bss_test', 'secret' => 'test-secret-not-real', 'active' => true]);
        $this->artisan('carriers:setup', ['--apply' => true]);
        $this->artisan('billing-codes:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-billing-codes.json'), '--apply' => true]);
        $this->artisan('carrier-plans:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-plans.json'), '--apply' => true]);
        $this->artisan('plans:load', ['file' => base_path('database/data/ecomobile-plans.json'), '--apply' => true]);
        $this->artisan('plans:load', ['file' => base_path('database/data/portal-plans.json'), '--apply' => true]);
    }

    private function api(string $path, array $headers = []): TestResponse
    {
        $ts = (string) (time() + $this->tick++);
        $server = $this->transformHeadersToServerVars($headers + ['X-Key-Id' => 'bss_test', 'X-Timestamp' => $ts,
            'X-Signature' => Signature::make('test-secret-not-real', $ts, 'GET', $path, ''), 'Accept' => 'application/json']);

        return $this->call('GET', $path, [], [], [], $server);
    }

    public function test_the_sync_gives_every_plan_and_answers_304_when_nothing_changed(): void
    {
        $r = $this->api('/api/v1/plans/sync')->assertOk();
        $this->assertSame(10, count($r->json('plans')));
        $five = collect($r->json('plans'))->firstWhere('code', 'ECO-5GB');
        $this->assertSame(['100098', '98', 'active', ['tmo'], 2000, 0], [$five['portal_plan_id'], $five['legacy_plan_code'], $five['status'],
            $five['networks'], $five['price_cents']['price'], $five['allowances']['hotspot_mb']]);
        $this->assertStringNotContainsStringIgnoringCase('telgoo', $r->getContent());
        $etag = $r->headers->get('ETag');

        $this->api('/api/v1/plans/sync', ['If-None-Match' => $etag])->assertStatus(304);   // nothing changed: cheap
        Plan::where('code', 'ECO-5GB')->update(['name' => '$20 Unlimited Talk & Text + 5GB Data']);
        $this->api('/api/v1/plans/sync', ['If-None-Match' => $etag])->assertOk()->assertJsonPath('plans.3.name', '$20 Unlimited Talk & Text + 5GB Data');
    }

    public function test_plans_sold_through_telgoo5_are_offered_while_their_carrier_creates_lines_there(): void
    {
        $codes = collect($this->api('/api/v1/plans?channel=portal&network=tmo')->assertOk()->json('plans'))->pluck('code');
        $this->assertTrue($codes->contains('ECO-5GB'));
        \App\Models\Carrier::where('code', 'pwg')->update(['handled_by' => 'bss']);
        $pwg = \App\Models\Carrier::where('code', 'pwg')->value('code');
        $codes = collect($this->api('/api/v1/plans?channel=portal&network=tmo&carrier='.$pwg)->assertOk()->json('plans'))->pluck('code');
        $this->assertSame(['ECO-1GB'], $codes->all());   // a SIM of a carrier the BSS runs directly: only plans with that carrier's plan
    }

    public function test_staff_see_bss_plans_against_telgoo5s_plan_list(): void
    {
        config(['services.telgoo5' => array_merge(config('services.telgoo5'), ['enabled' => true, 'base_url' => 'https://t5.test:8080', 'vendor_id' => 'V',
            'username' => 'u', 'password' => 'not-a-real-password', 'pin' => '0', 'agent_id' => 'a'])]);
        ServiceZip::create(['zip' => '33101', 'state' => 'FL', 'active' => true]);
        Http::fake(fn ($r) => str_ends_with($r->url(), '/authenticate') ? Http::response(['msg_code' => 'RESTAPI000', 'token' => 'T'])
            : Http::response(['msg_code' => 'RESTAPI000', 'token' => 'T2', 'data' => [
                ['plan_id' => '1', 'plan_code' => '103', 'plan_state' => 'FL', 'plan_name' => 'GSM: 30 Day - Unlimited Talk Text - 1GB Data', 'total_plan_price' => '10.00'],
                ['plan_id' => '2', 'plan_code' => '98', 'plan_state' => 'FL', 'plan_name' => 'GSM: 30 Day - Unlimited Talk Text - 5GB Data', 'total_plan_price' => '25.00'],
                ['plan_id' => '3', 'plan_code' => '104', 'plan_state' => 'FL', 'plan_name' => 'GSM: 30 Day - Unlimited Talk Text - 3GB Data', 'total_plan_price' => '15.00'],
            ]]));
        $this->staff('admin');
        $this->get(route('staff.plans.telgoo5', ['state' => 'FL']))->assertOk()
            ->assertSee('matches')->assertSee('price differs')->assertSee('data in the names differs')->assertSee('Telgoo5 does not offer code 109 in FL');
    }

    public function test_short_name_and_sale_switches_are_in_the_sync_and_the_switch_stops_a_port_order(): void
    {
        $plans = collect($this->api('/api/v1/plans/sync')->assertOk()->json('plans'))->keyBy('code');
        $this->assertSame(['1GB', 'No data', '20GB'], [$plans['ECO-1GB']['short_name'], $plans['ECO-NODATA']['short_name'], $plans['ECO-20GB']['short_name']]);
        $this->assertSame(['new' => true, 'port_in' => true], $plans['ECO-5GB']['sale']);

        Plan::where('code', 'ECO-1GB')->update(['allow_port_in' => false]);
        $this->assertSame(['new' => true, 'port_in' => false], collect($this->api('/api/v1/plans/sync')->json('plans'))->firstWhere('code', 'ECO-1GB')['sale']);
        try {
            app(\App\Orders\OrderService::class)->readLines(new \Illuminate\Http\Request(['lines' => [['carrier' => 'pwg', 'plan' => Plan::where('code', 'ECO-1GB')->value('id'),
                'iccid' => '8901260000000001236', 'type' => 'port', 'port' => ['number' => '3055557777', 'account' => '1', 'pin' => '1']]]]), 'FL');
            $this->fail('a port on a plan not sold for port-ins must be refused');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertSame('This plan is not sold for port-ins.', $e->errors()['lines.0.plan'][0]);
        }
    }

    public function test_data_top_ups_are_their_own_list_in_the_sync_and_never_start_a_line(): void
    {
        $base = Plan::where('code', 'ECO-5GB')->sole();
        $addon = app(\App\Plans\PlanService::class)->create(array_merge($base->only(\App\Plans\PlanService::DETAIL_FIELDS), [
            'code' => 'TOPUP-2GB', 'kind' => 'addon', 'addon_validity' => 'period', 'portal_plan_id' => null, 't5_plan_code' => '205',
            'name' => '2GB data top-up', 'data_mb' => 2048, 'high_speed_mb' => 2048, 'channels' => ['myaccount']]), 'test', 'test');
        app(\App\Plans\PlanService::class)->setPrice($addon, ['price' => 500, 'activation_fee' => 0, 'sim_fee' => 0], null, 'next_renewal', 'test', 'test');
        app(\App\Plans\PlanService::class)->setStatus($addon->fresh(), 'active', 'test', 'test');

        $r = $this->api('/api/v1/plans/sync')->assertOk();
        $this->assertNull(collect($r->json('plans'))->firstWhere('code', 'TOPUP-2GB'));
        $this->assertSame(['TOPUP-2GB', '2GB', 2048, ['type' => 'period'], 500, ['myaccount'], '205'], array_values(collect($r->json('addons')[0])
            ->only(['code', 'short_name', 'data_mb', 'validity', 'price_cents', 'legacy_plan_code', 'channels'])->map(fn ($v, $k) => $k === 'price_cents' ? $v['price'] : $v)->all()));
        $this->assertNull(collect($this->api('/api/v1/plans?channel=myaccount')->json('plans'))->firstWhere('code', 'TOPUP-2GB'));
        $this->assertNull(\App\Api\Neutral::plan('TOPUP-2GB'));   // an order cannot start a line on a top-up
    }

    public function test_the_top_up_file_loads_active_add_ons(): void
    {
        $this->artisan('plans:load', ['file' => base_path('database/data/topups.json'), '--apply' => true])->assertSuccessful();
        $addons = collect($this->api('/api/v1/plans/sync')->assertOk()->json('addons'))->keyBy('code');
        $this->assertCount(10, $addons);
        $this->assertSame(['tmo', 'days', 30, 'A2001', 'period'], [$addons['TOPUP-TMO-1GB']['networks'][0], $addons['TOPUP-TMO-1GB']['validity']['type'],
            $addons['TOPUP-TMO-1GB']['validity']['days'], $addons['TOPUP-ATT-1GB']['legacy_plan_code'], $addons['TOPUP-ATT-1GB']['validity']['type']]);
        $this->assertSame('active', $addons['HOTSPOT-ATT-20GB']['status']);
    }
}

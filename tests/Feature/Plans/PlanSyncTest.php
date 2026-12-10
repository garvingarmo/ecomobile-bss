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

    /** The plan says how its lines are activated (owner, Dec 10 2026): through Telgoo5 (its code) or directly (a carrier plan). */
    public function test_plans_activated_through_telgoo5_or_directly_as_the_plan_says(): void
    {
        $pwg = \App\Models\Carrier::where('code', 'pwg')->value('code');
        $codes = collect($this->api('/api/v1/plans?channel=portal&network=tmo&carrier='.$pwg)->assertOk()->json('plans'))->pluck('code');
        $this->assertTrue($codes->contains('ECO-5GB'));   // through Telgoo5: its Telgoo5 code is enough
        Plan::where('code', 'ECO-5GB')->update(['activate_via' => 'carrier']);
        $codes = collect($this->api('/api/v1/plans?channel=portal&network=tmo&carrier='.$pwg)->assertOk()->json('plans'))->pluck('code');
        $this->assertFalse($codes->contains('ECO-5GB'));   // directly with the carrier: no carrier plan linked, not offered
        $this->assertTrue($codes->contains('ECO-1GB'));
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

        // take Telgoo5's price for the ticked one (ECO-5GB: $20 in the BSS, $25 in Telgoo5)
        $this->post(route('staff.plans.telgoo5.sync'), ['kind' => 'plan', 'state' => 'FL', 'codes' => ['ECO-5GB', 'ECO-1GB'], 'existing_lines' => 'next_renewal',
            'reason' => 'match Telgoo5'])->assertSessionHas('ok', 'Price taken from Telgoo5: ECO-5GB $20.00 → $25.00.');
        $this->assertSame(2500, app(\App\Plans\PlanPricing::class)->current(Plan::where('code', 'ECO-5GB')->sole())['price']);
    }

    /** All served states in one read (owner, Dec 10 2026); a price is taken only when Telgoo5 has it the same in every state. */
    public function test_all_states_are_read_at_once_and_a_price_the_same_everywhere_is_taken(): void
    {
        config(['services.telgoo5' => array_merge(config('services.telgoo5'), ['enabled' => true, 'base_url' => 'https://t5.test:8080', 'vendor_id' => 'V',
            'username' => 'u', 'password' => 'not-a-real-password', 'pin' => '0', 'agent_id' => 'a'])]);
        ServiceZip::create(['zip' => '33101', 'state' => 'FL', 'active' => true]);
        ServiceZip::create(['zip' => '92101', 'state' => 'CA', 'active' => true]);
        $lists = 0;
        Http::fake(function ($r) use (&$lists) {
            if (str_ends_with($r->url(), '/authenticate')) {
                return Http::response(['msg_code' => 'RESTAPI000', 'token' => 'T']);
            }
            $lists++;
            $st = ($r->data()['zip_code'] ?? '') === '33101' ? 'FL' : 'CA';

            return Http::response(['msg_code' => 'RESTAPI000', 'token' => 'T2', 'data' => [
                ['plan_id' => '2', 'plan_code' => '98', 'plan_state' => $st, 'plan_name' => 'GSM: 30 Day - Unlimited Talk Text - 5GB Data', 'total_plan_price' => '25.00'],
                ['plan_id' => '3', 'plan_code' => '103', 'plan_state' => $st, 'plan_name' => 'GSM: 30 Day - Unlimited Talk Text - 1GB Data', 'total_plan_price' => $st === 'FL' ? '10.00' : '12.00'],
            ]]);
        });
        $this->staff('admin');
        $this->get(route('staff.plans.telgoo5'))->assertOk()->assertSee('<th>Carrier</th>', false)->assertSee('All states (2)')->assertSee('States read: CA, FL')
            ->assertSee('in 2 states')->assertSee('Telgoo5&#039;s price differs by state: CA $12.00, FL $10.00', false)->assertSee('varies');
        $this->assertSame(2, $lists);

        // taken from the lists just read (no second read); the plan whose price differs by state is not changed
        $this->post(route('staff.plans.telgoo5.sync'), ['kind' => 'plan', 'state' => 'ALL', 'codes' => ['ECO-5GB', 'ECO-1GB'], 'existing_lines' => 'next_renewal',
            'reason' => 'match Telgoo5'])->assertSessionHas('ok', 'Price taken from Telgoo5: ECO-5GB $20.00 → $25.00.');
        $this->assertSame(2, $lists);
        $this->assertSame(2500, app(\App\Plans\PlanPricing::class)->current(Plan::where('code', 'ECO-5GB')->sole())['price']);

        $this->get(route('staff.plans.telgoo5', ['state' => 'ALL', 'fresh' => 1]))->assertOk();   // Read Telgoo5 again
        $this->assertSame(4, $lists);
    }

    /** No service area loaded: the states and ZIPs come from the lines in service (owner, Dec 10 2026: "All states (0)"). */
    public function test_without_a_service_area_the_states_come_from_lines_in_service(): void
    {
        $this->artisan('carriers:setup', ['--apply' => true]);
        $c = \App\Models\Customer::create(['first_name' => 'A', 'last_name' => 'B', 'pin' => '1234', 'state' => 'WA', 'created_by' => 'test']);
        \App\Models\Line::create(['customer_id' => $c->id, 'carrier_id' => \App\Models\Carrier::where('code', 'pwg')->value('id'), 'plan_id' => Plan::first()->id,
            'msisdn' => '2065550100', 'iccid' => '8901260000000005100', 'zip' => '98101', 'status' => 'active', 'created_by' => 'test']);
        $this->assertSame(['WA' => '98101'], \App\Http\Controllers\Staff\Telgoo5Controller::stateZips());
        ServiceZip::create(['zip' => '33101', 'state' => 'FL', 'active' => true]);
        $this->assertSame(['FL' => '33101', 'WA' => '98101'], \App\Http\Controllers\Staff\Telgoo5Controller::stateZips());
    }

    public function test_top_ups_have_their_own_tab_and_sync_against_telgoo5s_top_up_list(): void
    {
        $this->artisan('plans:load', ['file' => base_path('database/data/topups.json'), '--apply' => true]);
        config(['services.telgoo5' => array_merge(config('services.telgoo5'), ['enabled' => true, 'base_url' => 'https://t5.test:8080', 'vendor_id' => 'V',
            'username' => 'u', 'password' => 'not-a-real-password', 'pin' => '0', 'agent_id' => 'a'])]);
        Http::fake(fn ($r) => str_ends_with($r->url(), '/authenticate') ? Http::response(['msg_code' => 'RESTAPI000', 'token' => 'T'])
            : Http::response(['msg_code' => 'RESTAPI000', 'token' => 'T2', 'data' => ['data_plans' => [
                ['plan_code' => '202', 'carrier' => 'TMB', 'amount' => 10, 'details' => '1GB Data Booster (U)'],
                ['plan_code' => '202', 'carrier' => 'VER', 'amount' => 12, 'details' => '1GB Data Booster (U)'],
                ['plan_code' => 'A2001', 'carrier' => 'BLUECONNECTSATT', 'amount' => 5, 'details' => '1 GB DATA ADDON'],
            ]]]));
        $this->staff('admin');
        $this->get(route('staff.topups'))->assertOk()->assertSee('TOPUP-TMO-1GB')->assertDontSee('ECO-5GB')->assertSee('New top-up');
        $this->artisan('plans:load', ['file' => base_path('database/data/ild-topups.json'), '--apply' => true]);
        $this->get(route('staff.topups', ['type' => 'ild']))->assertOk()->assertSee('ILD · Unlimited ILD')->assertSee('ILD-PROMO-1')->assertDontSee('TOPUP-TMO-1GB');
        $this->get(route('staff.plans'))->assertOk()->assertSee('ECO-5GB')->assertDontSee('TOPUP-TMO-1GB');
        $this->get(route('staff.plans.telgoo5', ['kind' => 'addon', 'state' => 'CA']))->assertOk()
            ->assertSee('1GB Data Booster (U)')->assertSee('price differs');   // A2001: $4 in the BSS, $5 in Telgoo5; 202 on T-Mobile matches
        $this->post(route('staff.plans.telgoo5.sync'), ['kind' => 'addon', 'state' => 'CA', 'codes' => ['TOPUP-ATT-1GB', 'TOPUP-TMO-1GB'],
            'existing_lines' => 'next_renewal', 'reason' => 'match Telgoo5'])->assertSessionHas('ok', 'Price taken from Telgoo5: TOPUP-ATT-1GB $4.00 → $5.00.');
        // bulk edit of the ticked ones opens the grid with only those
        $this->get(route('staff.plans.grid', ['kind' => 'addon', 'codes' => ['TOPUP-TMO-1GB']]))->assertOk()->assertSee('TOPUP-TMO-1GB')->assertDontSee('TOPUP-TMO-2GB');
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

    public function test_the_ild_top_up_file_loads_without_a_carrier_or_telgoo5_code(): void
    {
        $this->artisan('plans:load', ['file' => base_path('database/data/ild-topups.json'), '--apply' => true])->assertSuccessful();
        $ild = collect($this->api('/api/v1/plans/sync')->json('addons'))->where('type', 'ild')->keyBy('code');
        $this->assertCount(9, $ild);
        $this->assertSame(['unlimited', 'paygo', 'promo', 'active'], [$ild['ILD-UNL-10']['ild_kind'], $ild['ILD-PAYGO-5']['ild_kind'], $ild['ILD-PROMO-1']['ild_kind'], $ild['ILD-PROMO-1']['status']]);
    }
}

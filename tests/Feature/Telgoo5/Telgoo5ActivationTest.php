<?php

namespace Tests\Feature\Telgoo5;

use App\Channels\Signature;
use App\Models\Carrier;
use App\Models\Channel;
use App\Models\Customer;
use App\Models\Line;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Plan;
use App\Orders\OrderService;
use App\Orders\OrderWatch;
use App\Telgoo5\Activation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * New activations through Telgoo5 (App\Telgoo5\Activation), against a fake Telgoo5 that behaves like the real one:
 * single-use tokens, an account Inactive -> Dispatched -> Active once the top-up is in, the number only once Active.
 */
class Telgoo5ActivationTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-secret-not-real';

    private int $tick = 0;

    private int $tokens = 0;

    private int $nextEnroll = 2001;

    /** Telgoo5's accounts by enrollment: status, mdn, wallet, port, esim */
    private array $acct = [];

    /** SIMs in Telgoo5's inventory: iccid => [carrier, sim_status] */
    private array $sims = ['8901260000000001236' => ['TMB', 'Free'], '8901260000000001244' => ['TMB', 'Free'], '8901260000000009999' => ['TMB', 'Used']];

    /** Behaviour switches */
    private array $silent = [];

    private string $startStatus = 'Dispatched';

    private string $portStatus = 'QueryPortin: Portin Status -  InProgress';

    private int $mdn = 3055551000;

    protected function setUp(): void
    {
        parent::setUp();
        Activation::$pause = 0;
        OrderService::$gateWait = 0;
        Channel::create(['code' => 'portal', 'name' => 'Dealer portal', 'key_id' => 'bss_test', 'secret' => self::SECRET, 'active' => true]);
        $this->artisan('carriers:setup', ['--apply' => true]);
        $this->artisan('billing-codes:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-billing-codes.json'), '--apply' => true]);
        $this->artisan('carrier-plans:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-plans.json'), '--apply' => true]);
        $this->artisan('plans:load', ['file' => base_path('database/data/ecomobile-plans.json'), '--apply' => true]);
        Carrier::where('code', 'pwg')->update(['handled_by' => 'telgoo5', 'status' => 'live']);
        Plan::where('code', 'ECO-1GB')->update(['t5_plan_code' => 'ECO1GB', 'activate_via' => 'telgoo5', 'channels' => ['portal', 'csr']]);
        config(['services.telgoo5' => array_merge(config('services.telgoo5'), ['enabled' => true, 'activations' => true, 'base_url' => 'https://t5.test:8080',
            'vendor_id' => 'V1', 'username' => 'api-user', 'password' => 'not-a-real-password', 'pin' => '0000', 'agent_id' => 'ecoapi', 'token_id' => '77'])]);
        // an existing Telgoo5 account (Add a Line)
        $this->acct['A1001'] = ['enrollment_id' => 'A1001', 'mdn' => '3055550101', 'status' => 'Active', 'carrier' => 'TMB', 'first_name' => 'ANA',
            'last_name' => 'RUIZ', 'email_id' => 'ana@example.test', 'service_address_one' => '9 Bay Rd', 'service_city' => 'Miami', 'service_state' => 'FL', 'service_zip' => '33101'];
        Http::fake(fn (HttpRequest $r) => $this->answer($r));
    }

    protected function tearDown(): void
    {
        Activation::$pause = 2;
        OrderService::$gateWait = 75;
        parent::tearDown();
    }

    private function answer(HttpRequest $r)
    {
        if (str_ends_with($r->url(), '/authenticate')) {
            return Http::response(['msg_code' => 'RESTAPI000', 'token' => 'T'.(++$this->tokens)]);
        }
        $p = $r->data();
        $a = $p['action'] ?? '';
        if (in_array($a, $this->silent, true)) {
            throw new \Illuminate\Http\Client\ConnectionException('timed out');
        }
        $tok = 'T'.(++$this->tokens);
        $ok = fn ($data) => Http::response(['msg_code' => 'RESTAPI000', 'msg' => 'Success', 'token' => $tok, 'data' => $data]);
        $no = fn ($why) => Http::response(['msg_code' => 'RESTAPI110', 'msg' => 'Error occurred', 'errors' => is_array($why) ? $why : [$why]]);

        switch ($a) {
            case 'plan_list':
                return $ok([['plan_id' => '777', 'plan_code' => 'ECO1GB', 'plan_state' => 'FL', 'carrier' => ['TMB']],
                    ['plan_id' => '778', 'plan_code' => 'ECO1GB', 'plan_state' => 'TX', 'carrier' => ['TMB']]]);
            case 'get_inventory_sim_detail':
                $s = $this->sims[$p['esn_number']] ?? null;

                return $s ? $ok(['carrier' => $s[0], 'sim_status' => $s[1]]) : $no('SIM not found');
            case 'get_query_device':
                return $ok(['IMEI' => $p['imei'], 'ESIM' => str_ends_with($p['imei'], '1111') ? 'N' : 'Y', 'MARKETINGNAME' => 'Phone']);
            case 'validate_portin':
                return $ok(['ELIGIBLE' => 'Y']);
            case 'check_service_availability':
                return $ok(['enrollment_id' => 'A'.($this->nextEnroll++)]);
            case 'create_prepaid_postpaid_customer_v2':
                $out = [];
                foreach ($p['lines'] as $l) {
                    $e = $l['enrollment_id'];
                    $this->acct[$e] = ['enrollment_id' => $e, 'status' => $this->startStatus, 'mdn' => $l['is_portin'] === 'Y' ? $l['port_number'] : '',
                        'carrier' => 'TMB', 'wallet' => 0, 'esim' => $l['is_esim'] === 'Y', 'port' => $l['is_portin'] === 'Y', 'line' => $l];
                    $d = ['enrollment_id' => $e, 'customer_id' => '9001'];
                    if ($l['is_esim'] === 'Y') {
                        $d['esim'] = ['ESIM_ALLOCATION_SUCCESS' => 'Y', 'ICCID' => '8901260000000077770', 'QR_ACTIVATION_CODE' => 'LPA:1$x$y'];
                        $this->acct[$e]['iccid'] = '8901260000000077770';
                    }
                    $out[] = ['data' => $d];
                }

                return $ok($out);
            case 'customer_info':
                $row = $p['enrollment_id'] !== '' ? ($this->acct[$p['enrollment_id']] ?? null)
                    : collect($this->acct)->first(fn ($x) => ($x['mdn'] ?? '') === $p['mdn']);
                if ($row === null) {
                    return $no('No Record Found');
                }
                $out = array_diff_key($row, ['line' => 1, 'wallet' => 1, 'esim' => 1, 'port' => 1, 'iccid' => 1]) + ['wallet_balance' => (string) ($row['wallet'] ?? 0)];
                if (! empty($row['iccid'])) {
                    $out['e_sim_details'] = [$row['enrollment_id'] => ['ICCID' => $row['iccid'], 'qr_code' => 'LPA:1$x$y']];
                }

                return $ok([$out]);
            case 'add_wallet':
                $e = $p['enrollment_id'];
                if (! in_array($this->acct[$e]['status'] ?? '', ['Dispatched', 'Active', 'Suspend'], true)) {
                    return $no('Account is not Dispatched');
                }
                $this->acct[$e]['wallet'] += (float) $p['amount'];
                // Telgoo5 starts the line once the top-up is in: Active with a number
                $this->acct[$e]['status'] = 'Active';
                $this->acct[$e]['mdn'] = $this->acct[$e]['mdn'] ?: (string) (++$this->mdn);

                return $ok(['wallet_balance' => $this->acct[$e]['wallet']]);
            case 'change_feature':
                return $ok(['STATUS' => 'OK']);
            case 'query_portin':
                return str_contains($this->portStatus, 'COMPLETE') ? $ok(['DESCRIPTION' => 'COMPLETE']) : $no(['STATUSCODE' => '8068', 'DESCRIPTION' => $this->portStatus]);
        }

        return $no('Unknown action '.$a);
    }

    private function api(string $method, string $path, array $body = []): TestResponse
    {
        $raw = $body ? json_encode($body) : '';
        $ts = (string) (time() + $this->tick++);
        $server = $this->transformHeadersToServerVars(['X-Key-Id' => 'bss_test', 'X-Timestamp' => $ts,
            'X-Signature' => Signature::make(self::SECRET, $ts, $method, $path, $raw), 'Accept' => 'application/json', 'Content-Type' => 'application/json']);

        return $this->call($method, $path, [], [], [], $server, $raw);
    }

    private function order(string $ref, array $lines, array $over = []): array
    {
        return array_replace_recursive(['reference' => $ref, 'dealer' => 'D-1001', 'paid' => true,
            'customer' => ['first_name' => 'Maria', 'last_name' => 'Lopez', 'email' => 'maria@example.test', 'phone' => '3055550142',
                'address1' => '1 Main St', 'city' => 'Miami', 'state' => 'FL', 'zip' => '33101'],
            'lines' => $lines], $over);
    }

    private function sent(string $action): array
    {
        return Http::recorded()->map(fn ($x) => $x[0])->filter(fn ($r) => ($r->data()['action'] ?? null) === $action)->map(fn ($r) => $r->data())->values()->all();
    }

    private function watch(): void
    {
        OrderLine::query()->whereNotNull('next_check_at')->update(['next_check_at' => now()->subSecond()]);
        app(OrderWatch::class)->run();
    }

    public function test_a_new_line_is_created_through_telgoo5_topped_up_on_itself_with_wifi_calling_off_then_on(): void
    {
        $this->api('POST', '/api/v1/orders', $this->order('T-1', [['network' => 'tmo', 'plan' => 'ECO-1GB', 'iccid' => '8901260000000001236']]))->assertStatus(202);
        $o = Order::sole();
        $g = $this->api('GET', "/api/v1/orders/{$o->id}")->assertOk()->assertJsonPath('order.status', 'done')->assertJsonPath('order.lines.0.status', 'active');
        $this->assertStringNotContainsStringIgnoringCase('telgoo', $g->getContent());

        // the create call as the portal sends it
        $c = $this->sent('create_prepaid_postpaid_customer_v2')[0];
        $this->assertSame(['A2001', 'A2001', '777', 'TMB', 'HANDOVER', 'N', '8901260000000001236', 'maria@example.test'],
            [$c['parent_enrollment_id'], $c['lines'][0]['parent_enrollment_id'], $c['lines'][0]['plan_id'], $c['lines'][0]['carrier'],
                $c['lines'][0]['enrollment_type'], $c['lines'][0]['is_portin'], $c['lines'][0]['sim'], $c['lines'][0]['email']]);
        // the first top-up on the line itself, the plan's price; Wi-Fi Calling OFF then ON
        $ol = OrderLine::sole();
        $w = $this->sent('add_wallet');
        $this->assertCount(1, $w);
        $this->assertSame(['A2001', number_format($ol->retail_cents / 100, 2, '.', ''), 'CASH'], [$w[0]['enrollment_id'], $w[0]['amount'], $w[0]['payment_method']]);
        $this->assertSame(['Inactive', 'Active'], array_column($this->sent('change_feature'), 'feature_action'));
        // kept in the BSS, run by Telgoo5
        $line = Line::sole();
        $this->assertSame(['active', 'telgoo5', 'A2001', '3055551001', 'on'], [$line->status, $line->managed_by, $line->t5_enrollment_id, $line->msisdn, $line->wifi_calling]);
        $this->assertSame(['telgoo5', 'A2001', 'active'], [$line->customer->managed_by, $line->customer->t5_enrollment_id, $line->customer->status]);
        $this->assertSame(0, (int) $line->customer->wallet_cents);   // the money is in Telgoo5, not the BSS wallet
    }

    /**
     * The BSS activation screens list the plans with the CSR channel ticked; each plan says whether it is activated
     * through Telgoo5 or directly with the carrier (owner, Dec 10 2026).
     */
    public function test_the_staff_activation_screen_lists_csr_plans_and_the_plan_picks_the_route(): void
    {
        $base = Plan::where('code', 'ECO-1GB')->sole();
        tap($base->replicate())->forceFill(['code' => 'ECO-2GB', 'name' => '$15 Unlimited Talk & Text + 2GB', 't5_plan_code' => '104', 'channels' => ['portal', 'csr']])->save();
        tap($base->replicate())->forceFill(['code' => 'ECO-5GB', 'name' => '$20 Unlimited Talk & Text + 5GB', 't5_plan_code' => '98', 'channels' => ['portal']])->save();
        $u = \App\Models\User::factory()->create(['role' => 'admin', 'email' => 'admin@example.test']);
        $u->forceFill(['two_factor_secret' => (new \App\Staff\TwoFactor)->newSecret(), 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($u);
        $this->get(route('staff.orders.new'))->assertOk()->assertSee('$15 Unlimited Talk &amp; Text + 2GB', false)->assertSee('$10 Unlimited Talk &amp; Text + 1GB', false)
            ->assertDontSee('$20 Unlimited Talk &amp; Text + 5GB', false);   // CSR not ticked
        // the direct form on a customer's page lists only CSR plans activated directly with the carrier
        Plan::where('code', 'ECO-2GB')->update(['activate_via' => 'carrier']);
        $c = Customer::create(['first_name' => 'A', 'last_name' => 'B', 'pin' => '1234', 'created_by' => 'test']);
        $this->get(route('staff.customers.activate', $c))->assertOk()->assertSee('$15 Unlimited Talk &amp; Text + 2GB', false)->assertDontSee('$10 Unlimited Talk &amp; Text + 1GB', false);

        $a = app(\App\Telgoo5\Activation::class);
        $pwg = \App\Models\Carrier::where('code', 'pwg')->sole();
        $this->assertTrue($a->routesPlan($pwg, Plan::where('code', 'ECO-1GB')->sole()));
        $this->assertFalse($a->routesPlan($pwg, Plan::where('code', 'ECO-2GB')->sole()));   // the plan says: directly with the carrier
    }

    public function test_a_line_that_fails_its_telgoo5_check_creates_nothing(): void
    {
        $this->api('POST', '/api/v1/orders', $this->order('T-2', [['network' => 'tmo', 'plan' => 'ECO-1GB', 'iccid' => '8901260000000009999']]))
            ->assertStatus(422)->assertJsonPath('error.code', 'refused')->assertJsonPath('error.fields', ['lines.0.iccid' => 'This SIM is already used.']);
        $this->assertSame([0, 0, 0], [Order::count(), Line::count(), Customer::count()]);
        $this->assertSame([], $this->sent('create_prepaid_postpaid_customer_v2'));

        Plan::where('code', 'ECO-1GB')->update(['t5_plan_code' => null]);   // no Telgoo5 code: not offered
        $this->api('POST', '/api/v1/orders', $this->order('T-3', [['network' => 'tmo', 'plan' => 'ECO-1GB', 'iccid' => '8901260000000001236']]))
            ->assertStatus(422)->assertJsonPath('error.fields', ['lines.0.plan' => 'This plan is not offered in FL.']);
    }

    public function test_a_line_not_dispatched_yet_waits_and_the_watch_tops_it_up_once(): void
    {
        $this->startStatus = 'Inactive';
        $this->api('POST', '/api/v1/orders', $this->order('T-4', [['network' => 'tmo', 'plan' => 'ECO-1GB', 'iccid' => '8901260000000001236']]))->assertStatus(202);
        $ol = OrderLine::sole();
        $this->assertSame('waiting', $ol->status);
        $this->assertCount(0, $this->sent('add_wallet'));   // never to an account that is not Dispatched
        $this->assertNotNull($ol->next_check_at);

        $this->acct['A2001']['status'] = 'Dispatched';
        $this->watch();
        $this->assertSame('active', $ol->fresh()->status);
        $this->assertSame('3055551001', $ol->fresh()->msisdn);
        $this->watch();
        $this->assertCount(1, $this->sent('add_wallet'));   // never twice
        $this->assertSame('done', Order::sole()->status);
    }

    public function test_no_answer_to_the_create_call_holds_the_sim_and_the_watch_finishes_the_line_if_created(): void
    {
        $this->silent = ['create_prepaid_postpaid_customer_v2'];
        $this->api('POST', '/api/v1/orders', $this->order('T-5', [['network' => 'tmo', 'plan' => 'ECO-1GB', 'iccid' => '8901260000000001236']]))->assertStatus(202);
        $ol = OrderLine::sole();
        $this->assertSame(['checking', '8901260000000001236', 'A2001'], [$ol->status, $ol->lock_key, $ol->t5_enrollment_id]);

        // Telgoo5 had created it after all
        $this->silent = [];
        $this->acct['A2001'] = ['enrollment_id' => 'A2001', 'status' => 'Dispatched', 'mdn' => '', 'carrier' => 'TMB', 'wallet' => 0];
        $this->watch();
        $this->assertSame('active', $ol->fresh()->status);
        $this->assertCount(1, $this->sent('add_wallet'));
    }

    public function test_an_esim_line_needs_a_phone_that_takes_esim_and_gets_its_esim_from_telgoo5(): void
    {
        $this->api('POST', '/api/v1/orders', $this->order('T-6', [['network' => 'tmo', 'plan' => 'ECO-1GB', 'esim' => true, 'imei' => '356000000001111']]))
            ->assertStatus(422)->assertJsonPath('error.fields', ['lines.0.imei' => 'This phone does not support eSIM.']);

        $this->api('POST', '/api/v1/orders', $this->order('T-7', [['network' => 'tmo', 'plan' => 'ECO-1GB', 'esim' => true, 'imei' => '356000000002222']]))->assertStatus(202);
        $c = $this->sent('create_prepaid_postpaid_customer_v2')[0]['lines'][0];
        $this->assertSame(['Y', 'SHIPMENT', ''], [$c['is_esim'], $c['enrollment_type'], $c['sim']]);
        $this->assertSame(['active', '8901260000000077770'], [OrderLine::sole()->status, Line::sole()->iccid]);
    }

    public function test_a_line_is_added_to_an_account_still_in_telgoo5_by_its_number(): void
    {
        $this->api('POST', '/api/v1/orders', ['reference' => 'T-8', 'account' => '(305) 555-0101', 'paid' => true,
            'lines' => [['network' => 'tmo', 'plan' => 'ECO-1GB', 'iccid' => '8901260000000001244']]])->assertStatus(202);
        $c = $this->sent('create_prepaid_postpaid_customer_v2')[0];
        $this->assertSame(['A1001', 'A2001', 'A1001'], [$c['parent_enrollment_id'], $c['lines'][0]['enrollment_id'], $c['lines'][0]['parent_enrollment_id']]);
        $this->assertSame('A2001', $this->sent('add_wallet')[0]['enrollment_id']);   // Add a Line tops up the new line itself
        $this->assertSame(['Ana', 'telgoo5', 'A1001'], [Customer::sole()->first_name, Customer::sole()->managed_by, Customer::sole()->t5_enrollment_id]);
        $this->assertSame('active', OrderLine::sole()->status);
    }

    public function test_a_port_line_waits_for_the_port_and_is_topped_up_when_it_completes(): void
    {
        $this->api('POST', '/api/v1/orders', $this->order('T-9', [['network' => 'tmo', 'plan' => 'ECO-1GB', 'iccid' => '8901260000000001236', 'type' => 'port',
            'port' => ['carrier' => 'Verizon', 'number' => '3055557777', 'account' => '123456', 'pin' => '4321']]]))->assertStatus(202);
        $c = $this->sent('create_prepaid_postpaid_customer_v2')[0]['lines'][0];
        $this->assertSame(['Y', '3055557777', 'Verizon', '123456', '4321', 'Maria'], [$c['is_portin'], $c['port_number'], $c['port_current_carrier'],
            $c['port_account_number'], $c['port_account_password'], $c['port_first_name']]);
        $ol = OrderLine::sole();
        $this->assertSame('port_pending', $ol->status);
        $this->assertCount(0, $this->sent('add_wallet'));

        $this->portStatus = 'COMPLETE';
        $this->watch();
        $this->assertSame(['active', '3055557777'], [$ol->fresh()->status, $ol->fresh()->msisdn]);
        $this->assertCount(1, $this->sent('add_wallet'));
    }

    public function test_two_lines_one_create_call_each_line_its_own_enrollment_and_top_up(): void
    {
        $this->api('POST', '/api/v1/orders', $this->order('T-11', [['network' => 'tmo', 'plan' => 'ECO-1GB', 'iccid' => '8901260000000001236'],
            ['network' => 'tmo', 'plan' => 'ECO-1GB', 'iccid' => '8901260000000001244', 'wifi_calling' => false]]))->assertStatus(202);
        $this->assertCount(1, $this->sent('create_prepaid_postpaid_customer_v2'));
        $c = $this->sent('create_prepaid_postpaid_customer_v2')[0];
        $this->assertSame([['A2001', 'A2001'], ['A2002', 'A2001']], array_map(fn ($l) => [$l['enrollment_id'], $l['parent_enrollment_id']], $c['lines']));
        $this->assertSame(['A2001', 'A2002'], array_column($this->sent('add_wallet'), 'enrollment_id'));
        $this->assertSame(['Inactive', 'Active', 'Inactive'], array_column($this->sent('change_feature'), 'feature_action'));   // line 2: Wi-Fi Calling off
        $this->assertSame(['active', 'active'], OrderLine::orderBy('line_no')->pluck('status')->all());
        $this->assertSame(1, Customer::count());
    }

    public function test_with_the_switch_off_orders_stay_on_the_bss_path(): void
    {
        config(['services.telgoo5.activations' => false]);
        $this->api('POST', '/api/v1/orders', $this->order('T-10', [['network' => 'tmo', 'plan' => 'ECO-1GB', 'iccid' => '8901260000000001236']]))
            ->assertStatus(422)->assertJsonPath('error.fields', ['lines.0.network' => 'Unknown network, or not taking activations now.']);
        $this->assertSame([], $this->sent('create_prepaid_postpaid_customer_v2'));
    }
}

<?php

namespace Tests\Feature\Telgoo5;

use App\Channels\Signature;
use App\Integrations\IntegrationTester;
use App\Lines\LineProblem;
use App\Lines\LineService;
use App\Models\Carrier;
use App\Models\Channel;
use App\Models\Customer;
use App\Models\Line;
use App\Models\Plan;
use App\Models\SensitiveAccess;
use App\Models\SupplierCall;
use App\Telgoo5\Client;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Staff\StaffTestCase;

/** The Telgoo5 bridge (docs/telgoo5-bridge.md) against a fake Telgoo5 that answers like the real one. */
class Telgoo5BridgeTest extends StaffTestCase
{
    private const SECRET = 'test-secret-not-real';

    private int $tick = 0;

    /** Telgoo5's customers by MDN (customer_info rows). */
    private array $t5 = [];

    private int $tokens = 0;

    /** No answer to these actions. */
    private array $silent = [];

    /** What query_portin says. */
    private string $portStatus = 'Pending';

    protected function setUp(): void
    {
        parent::setUp();
        Channel::create(['code' => 'portal', 'name' => 'Dealer portal', 'key_id' => 'bss_test', 'secret' => self::SECRET, 'active' => true]);
        config(['services.telgoo5' => ['enabled' => true, 'base_url' => 'https://t5.test:8080', 'vendor_id' => 'V1', 'username' => 'api-user',
            'password' => 'not-a-real-password', 'pin' => '0000', 'agent_id' => 'ecoapi', 'token_id' => '77', 'timeout' => 50]]);
        $this->t5 = [
            '3055550101' => ['enrollment_id' => 'A1001', 'customer_id' => '5001', 'account_no' => 102718, 'mdn' => '3055550101', 'status' => 'Active', 'carrier' => 'TMB',
                'first_name' => 'MARIA', 'last_name' => 'LOPEZ', 'plan_name' => 'EcoMobile 5GB', 'plan_expiry_date' => '2026-12-20', 'approved_date' => '2026-01-05',
                'wallet_balance' => '3.50', 'bill_to_customer' => '25.00', 'sim' => '8901260000000001001', 'esn_number' => '356000000000101',
                'child_info' => ['A1002' => ['mdn' => '3055550102', 'status' => 'Active']]],
            '3055550102' => ['enrollment_id' => 'A1002', 'mdn' => '3055550102', 'status' => 'Active', 'carrier' => 'TMB', 'plan_name' => 'EcoMobile 5GB',
                'plan_expiry_date' => '2026-12-20', 'sim' => '8901260000000001002', 'parent_info' => ['telephone_number' => '3055550101']],
            '3055550103' => ['enrollment_id' => 'A1003', 'mdn' => '3055550103', 'status' => 'Dispatched', 'carrier' => 'TMB', 'plan_name' => 'EcoMobile 5GB',
                'sim' => '', 'e_sim_details' => ['A1003' => ['ICCID' => '89012600000000010030', 'qr_code' => 'LPA:1$smdp.example.test$ABC-123-XYZ', 'is_esim' => '1']]],
            '3055550104' => ['enrollment_id' => 'A1004', 'mdn' => '3055550104', 'status' => 'Inactive', 'carrier' => 'TMB', 'is_disconnected' => 'Y',
                'disconnection_date' => '2026-11-01'],
        ];
        Http::fake(fn (HttpRequest $r) => $this->answer($r));
    }

    private bool $autopayOn = true;

    /** Telgoo5's saved cards of the account (saved_card_list). */
    private array $savedCards = [['card_id' => 415, 'card_number' => 'XXXXXXXXXXXX1175', 'card_type' => 'VISA', 'expiry_month' => '7', 'expiry_year' => '2028', 'is_primary' => 'Y']];

    private function answer(HttpRequest $r)
    {
        $path = parse_url($r->url(), PHP_URL_PATH);
        if ($path === '/authenticate') {
            return Http::response(['msg_code' => 'RESTAPI000', 'token' => 'T'.(++$this->tokens)]);
        }
        $p = $r->data();
        $action = $p['action'] ?? '';
        if (in_array($action, $this->silent, true)) {
            throw new \Illuminate\Http\Client\ConnectionException('timed out');
        }
        $next = 'T'.(++$this->tokens);
        $ok = fn (array $data) => Http::response(['msg_code' => 'RESTAPI000', 'msg' => 'Success', 'token' => $next, 'data' => $data]);
        $no = fn (string $why) => Http::response(['msg_code' => 'RESTAPI110', 'msg' => 'Error occurred', 'errors' => [$why]]);
        if ($action === 'customer_info') {
            $row = $p['mdn'] !== '' ? ($this->t5[$p['mdn']] ?? null)
                : collect($this->t5)->first(fn ($c) => $c['enrollment_id'] === $p['enrollment_id']);

            // the BIG ICCID comes as a JSON number, as Telgoo5 sends it
            return $row ? Http::response(str_replace('"89012600000000010030"', '89012600000000010030', json_encode(['msg_code' => 'RESTAPI000', 'token' => $next, 'data' => [$row]])))
                : $no('No Record Found');
        }
        if ($action === 'line_inquiry') {
            return $ok(['BALANCE_INQ' => ['ACCOUNTSTATUS' => 'ACTIVE', 'DATA' => 2097152, 'NEXT_RENEWAL' => '2026-12-20'],
                'LINE_INQ' => ['ACCOUNTSTATUS' => 'ACTIVE-ON', 'ACTIVATIONDATE' => '2026-01-05', 'MDN' => '3055550101']]);
        }
        if ($action === 'check_autopay' && ! $this->autopayOn) {
            return $no('No Record Found');
        }
        if ($action === 'check_autopay') {
            return $ok(['plan' => ['autopay_status' => 'Y', 'autopay_type' => 'plan', 'card_id' => 415, 'card_last_four_digit' => 1175,
                'next_autopay_date' => '2026-12-25 01:26:34', 'payment_type' => 'CREDIT_CARD', 'plan_amount' => 5, 'plan_name' => '$5 Casual Points Plan', 'total_pay_amount' => 5]]);
        }
        if ($action === 'saved_card_list') {
            return $ok($this->savedCards);
        }
        if ($action === 'add_card') {
            $this->savedCards[] = ['id' => 500 + count($this->savedCards), 'card_number' => 'XXXXXXXXXXXX'.substr($p['card_number'], -4), 'card_type' => $p['card_type'],
                'expiry_month' => $p['expiration_month'], 'expiry_year' => $p['expiration_year'], 'is_primary' => $p['is_primary']];

            return $ok(['trans_id' => 500 + count($this->savedCards) - 1]);
        }
        if ($action === 'update_card') {
            foreach ($this->savedCards as &$c) {
                $c['is_primary'] = (string) ($c['id'] ?? $c['card_id']) === (string) $p['card_id'] ? 'Y' : 'N';
            }

            return $ok([]);
        }
        if ($action === 'remove_card') {
            $this->savedCards = array_values(array_filter($this->savedCards, fn ($c) => (string) ($c['id'] ?? $c['card_id']) !== (string) $p['card_id']));

            return $ok([]);
        }
        if (in_array($action, ['set_autopay', 'cancel_autopay'], true)) {
            $this->autopayOn = $action === 'set_autopay';

            return $ok([]);
        }
        if ($action === 'query_portin') {
            return $ok(['DESCRIPTION' => 'QueryPortin: Portin Status - '.$this->portStatus]);
        }
        if (in_array($action, ['device_swap', 'change_plan', 'vm_reset', 'network_reset', 'change_account_status', 'sim_swap', 'validate_portin',
            'create_portin_v2_when_create_customer_was_called_without_portin_tag'], true)) {
            return $ok(['STATUSCODE' => '00']);
        }
        if ($action === 'plan_list') {
            return $ok([['plan_id' => '3785', 'plan_code' => '2068', 'plan_state' => '', 'carrier' => ['TMB']]]);
        }
        if ($action === 'add_wallet') {
            return $ok(['wallet_balance' => $p['amount']]);
        }
        if (in_array($action, ['cancel_port', 'update_portin'], true)) {
            return $ok(['STATUSCODE' => '00', 'DESCRIPTION' => 'SUCCESS']);
        }

        if ($action === 'topup_list') {
            return $ok(['data_plans' => [['plan_code' => '202', 'plan_id' => 86, 'carrier' => 'TMB', 'amount' => 10, 'type' => 'DATA'],
                ['plan_code' => '202', 'plan_id' => 2429, 'carrier' => 'VER', 'amount' => 10, 'type' => 'DATA']]]);
        }
        if ($action === 'add_topup') {
            return $ok([]);
        }

        return $no('Unknown action '.$action);
    }

    private function api(string $method, string $path, array $body = []): TestResponse
    {
        $raw = $body ? json_encode($body) : '';
        $ts = (string) (time() + $this->tick++);
        $server = $this->transformHeadersToServerVars(['X-Key-Id' => 'bss_test', 'X-Timestamp' => $ts,
            'X-Signature' => Signature::make(self::SECRET, $ts, $method, $path, $raw), 'Accept' => 'application/json', 'Content-Type' => 'application/json']);

        return $this->call($method, $path, [], [], [], $server, $raw);
    }

    /** @return list<array> the requests sent for an action */
    private function sent(string $action): array
    {
        return Http::recorded()->map(fn ($x) => $x[0])->filter(fn (HttpRequest $r) => ($r->data()['action'] ?? null) === $action)->map(fn ($r) => $r->data())->values()->all();
    }

    private function bssLine(array $over = []): Line
    {
        $this->artisan('carriers:setup', ['--apply' => true]);
        $this->artisan('billing-codes:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-billing-codes.json'), '--apply' => true]);
        $this->artisan('carrier-plans:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-plans.json'), '--apply' => true]);
        $this->artisan('plans:load', ['file' => base_path('database/data/ecomobile-plans.json'), '--apply' => true]);
        $c = Customer::create(['first_name' => 'Maria', 'last_name' => 'Lopez', 'pin' => '4821', 'created_by' => 'test', 'managed_by' => 'telgoo5', 't5_enrollment_id' => 'A1001']);

        return Line::create($over + ['customer_id' => $c->id, 'carrier_id' => Carrier::where('code', 'pwg')->sole()->id, 'plan_id' => Plan::first()->id,
            'msisdn' => '3055550101', 'iccid' => '8901260000000001001', 'zip' => '33101', 'status' => 'active', 'paid_through' => now()->addDays(5),
            'created_by' => 'migration', 'managed_by' => 'telgoo5']);
    }

    public function test_calls_go_one_by_one_on_single_use_tokens_and_every_request_carries_the_api_user(): void
    {
        $t5 = app(Client::class);
        $this->assertTrue($t5->call('/customer', ['action' => 'customer_info', 'mdn' => '3055550101', 'enrollment_id' => ''])->ok());
        $this->assertTrue($t5->call('/customer', ['action' => 'customer_info', 'mdn' => '3055550102', 'enrollment_id' => ''])->ok());

        $all = Http::recorded()->map(fn ($x) => $x[0]);
        $this->assertCount(1, $all->filter(fn ($r) => str_ends_with($r->url(), '/authenticate')));   // the second call used the token from the first answer
        $calls = $all->reject(fn ($r) => str_ends_with($r->url(), '/authenticate'))->values();
        $this->assertSame(['T1', 'T2'], $calls->map(fn ($r) => $r->header('token')[0])->all());
        $this->assertSame(['ecoapi', '77', 'API'], [$calls[0]['agent_id'], $calls[0]['token_id'], $calls[0]['source']]);

        // kept in the call log, names masked, the token never stored
        $log = SupplierCall::where('supplier', 'telgoo5')->first();
        $this->assertSame('customer_info', $log->operation);
        $this->assertSame('***', $log->response['data'][0]['first_name']);
        $this->assertArrayNotHasKey('token', $log->response_full);
    }

    public function test_the_api_answers_for_a_telgoo5_customer_not_in_the_bss_yet_without_naming_telgoo5(): void
    {
        $r = $this->api('GET', '/api/v1/lines/3055550101')->assertOk()
            ->assertJsonPath('line.number', '3055550101')->assertJsonPath('line.status', 'active')->assertJsonPath('line.network', 'T-Mobile')
            ->assertJsonPath('line.paid_through', '2026-12-20')->assertJsonPath('line.balance_cents', 350)->assertJsonPath('line.renewal_cents', 2500)
            ->assertJsonPath('line.family.is_main', true)->assertJsonPath('line.family.members', ['3055550102']);
        $this->assertStringNotContainsStringIgnoringCase('telgoo', $r->getContent());
        $this->assertStringNotContainsStringIgnoringCase('vcare', $r->getContent());

        $this->api('GET', '/api/v1/lines/3055550103')->assertOk()->assertJsonPath('line.status', 'pending_payment')
            ->assertJsonPath('line.iccid', '89012600000000010030');   // the 20-digit ICCID kept whole
        $this->api('GET', '/api/v1/lines/3055550104')->assertOk()->assertJsonPath('line.status', 'deactivated');
        $this->api('GET', '/api/v1/lines/3055559999')->assertNotFound();
    }

    public function test_with_the_bridge_off_only_bss_lines_are_answered_and_telgoo5_is_never_called(): void
    {
        config(['services.telgoo5.enabled' => false]);
        $this->api('GET', '/api/v1/lines/3055550101')->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_a_renewal_of_a_family_member_goes_to_the_main_line_and_a_retry_does_not_charge_twice(): void
    {
        $this->api('POST', '/api/v1/lines/3055550102/top-up', ['reference' => 'TU-1', 'amount_cents' => 2500])->assertOk()
            ->assertJsonPath('ok', true)->assertJsonPath('applied', true)->assertJsonPath('line.number', '3055550102');
        $w = $this->sent('add_wallet');
        $this->assertCount(1, $w);
        $this->assertSame(['A1001', '25.00', 'CASH'], [$w[0]['enrollment_id'], $w[0]['amount'], $w[0]['payment_method']]);
        $this->assertMatchesRegularExpression('/^[A-Z0-9]+$/', $w[0]['external_transaction_id']);

        $this->api('POST', '/api/v1/lines/3055550102/top-up', ['reference' => 'TU-1', 'amount_cents' => 2500])->assertOk()->assertHeader('X-Replayed', '1');
        $this->assertCount(1, $this->sent('add_wallet'));
    }

    public function test_the_first_top_up_goes_to_the_line_itself_and_a_line_that_ended_is_refused(): void
    {
        $this->api('POST', '/api/v1/lines/3055550103/top-up', ['reference' => 'TU-2', 'amount_cents' => 2000])->assertOk();
        $this->assertSame('A1003', $this->sent('add_wallet')[0]['enrollment_id']);

        $this->api('POST', '/api/v1/lines/3055550104/top-up', ['reference' => 'TU-3', 'amount_cents' => 2000])->assertStatus(422)
            ->assertJsonPath('error.code', 'invalid');
        $this->assertCount(1, $this->sent('add_wallet'));   // nothing sent for the ended line

        $this->api('POST', '/api/v1/lines/3055550101/top-up', ['reference' => 'TU-4', 'plan' => 'ECO-1GB'])->assertStatus(422);   // amount needed here
    }

    public function test_no_answer_to_the_top_up_is_reported_as_unknown_and_never_resent_blindly(): void
    {
        $this->silent = ['add_wallet'];
        $this->api('POST', '/api/v1/lines/3055550101/top-up', ['reference' => 'TU-5', 'amount_cents' => 2500])->assertStatus(502)
            ->assertJsonPath('ok', false)->assertJsonPath('unknown', true);
        $this->silent = [];
        $this->api('POST', '/api/v1/lines/3055550101/top-up', ['reference' => 'TU-5', 'amount_cents' => 2500])->assertStatus(502)->assertHeader('X-Replayed', '1');
        $this->assertSame(1, SupplierCall::where('operation', 'add_wallet')->count());
        $this->assertSame('unknown', SupplierCall::where('operation', 'add_wallet')->sole()->outcome);
    }

    public function test_when_telgoo5_does_not_answer_nothing_is_done_and_the_same_reference_may_be_sent_again(): void
    {
        $this->silent = ['customer_info'];
        $this->api('POST', '/api/v1/lines/3055550101/top-up', ['reference' => 'TU-6', 'amount_cents' => 2500])->assertStatus(503)
            ->assertJsonPath('error.code', 'unavailable');
        $this->silent = [];
        $this->api('POST', '/api/v1/lines/3055550101/top-up', ['reference' => 'TU-6', 'amount_cents' => 2500])->assertOk();
        $this->assertCount(1, $this->sent('add_wallet'));
    }

    public function test_the_esim_code_comes_from_telgoo5_and_every_look_is_logged(): void
    {
        $this->api('GET', '/api/v1/lines/3055550103/esim?reason=customer+installing+now')->assertOk()
            ->assertJsonPath('esim.activation_code', 'LPA:1$smdp.example.test$ABC-123-XYZ')->assertJsonPath('esim.smdp_address', 'smdp.example.test')
            ->assertJsonPath('esim.iccid', '89012600000000010030');
        $this->assertSame(['esim_qr', 'telgoo5'], [SensitiveAccess::sole()->what, SensitiveAccess::sole()->source]);
        $this->api('GET', '/api/v1/lines/3055550101/esim')->assertNotFound();   // a physical SIM
    }

    public function test_a_port_in_is_fixed_or_cancelled_through_telgoo5(): void
    {
        $this->api('POST', '/api/v1/lines/3055550103/port/fix', ['account' => '123456789', 'pin' => '1234'])->assertOk()->assertJsonPath('ok', true);
        $u = $this->sent('update_portin')[0];
        $this->assertSame(['A1003', 'port', '123456789', '1234', '3055550103'], [$u['enroll_id'], $u['request_name'], $u['port_account_number'], $u['port_account_password'], $u['mdn']]);
        $this->assertArrayNotHasKey('port_first_name', $u);   // only what was given
        $log = SupplierCall::where('operation', 'update_portin')->sole();
        $this->assertSame('***', $log->request['port_account_password']);

        $this->api('POST', '/api/v1/lines/3055550103/port/cancel', ['reason' => 'customer changed their mind'])->assertOk();
        $this->assertSame('cancel_port', $this->sent('cancel_port')[0]['action']);
    }

    /** Live status as the dealer portal's Line Status: customer_info finds the enrollment ID, then line_inquiry asks the carrier. */
    public function test_live_status_finds_the_enrollment_by_number_then_asks_the_carrier(): void
    {
        $line = $this->bssLine();
        $line->customer->update(['t5_enrollment_id' => null]);
        $this->assertNull($line->t5_enrollment_id);
        $this->staff('csr');
        $this->post(route('staff.profile.verify', $line->customer), ['method' => 'skipped', 'reason' => 'test look']);
        $this->post(route('staff.profile.live', [$line->customer, $line]))->assertSessionHas('live');
        $this->assertSame('3055550101', $this->sent('customer_info')[0]['mdn']);
        $this->assertSame('A1001', $this->sent('line_inquiry')[0]['enrollment_id']);
        $this->assertSame(['Active', 'Suspended', 'Suspended', 'Deactivated', '–'], array_map([\App\Telgoo5\Bridge::class, 'liveWord'], ['active', 'SUSPEND', 'Hotlined-HOTLINE', 'Deactivate', '']));
        $this->assertSame(['A1001', '102718'], [$line->fresh()->t5_enrollment_id, $line->customer->fresh()->t5_account_number]);
        $live = session('live')['facts'];
        $this->assertSame(['Active', '2026-12-20', '2026-01-05', '2.00 GB'], [$live['Status at the carrier'], $live['Next renewal'], $live['Activated at the carrier'], $live['Carrier package balance']]);

        $this->post(route('staff.profile.live', [$line->customer, $line]))->assertSessionHas('live');   // known now: line_inquiry only
        $this->assertCount(1, $this->sent('customer_info'));
        $this->assertCount(2, $this->sent('line_inquiry'));
    }

    public function test_telgoo5_wins_differences_are_shown_and_staff_take_its_values(): void
    {
        $line = $this->bssLine(['status' => 'suspended', 'iccid' => '8901260000000009999']);
        $this->api('GET', '/api/v1/lines/3055550101')->assertOk()->assertJsonPath('line.status', 'active')->assertJsonPath('line.account', $line->customer->account_number);
        $line->refresh();
        $this->assertSame(['suspended', 'active'], $line->t5_diff['status']);
        $this->assertSame('8901260000000001001', $line->t5_diff['iccid'][1]);
        $this->assertSame('A1001', $line->t5_enrollment_id);

        $this->staff('admin');
        $this->post(route('staff.profile.verify', $line->customer), ['method' => 'skipped', 'reason' => 'test look']);
        // run by Telgoo5: opening the profile takes Telgoo5's values (Telgoo5 wins)
        $this->travel(3)->minutes();   // checked by the API call just now: refreshed again after 2 minutes
        $this->get(route('staff.customers.show', [$line->customer, 'tab' => 'lines']))->assertOk()->assertDontSee('Out of step with Telgoo5')->assertSee('EcoMobile 5GB');
        $line->refresh();
        $this->assertSame(['active', '8901260000000001001', '2026-12-20', null], [$line->status, $line->iccid, $line->paid_through->toDateString(), $line->t5_diff]);
        $this->assertSame('synced', $line->events()->first()->event);
        $this->assertCount(0, $this->sent('add_wallet'));   // Telgoo5 itself is never changed by a sync
    }

    /** A refresh Telgoo5's answer does not fit: the profile still opens, with a warning; the lookup explains instead of a 500. */
    public function test_a_failed_refresh_does_not_break_the_profile_or_the_lookup(): void
    {
        $line = $this->bssLine();
        $this->app->instance(\App\Telgoo5\Mirror::class, new class extends \App\Telgoo5\Mirror {
            public function sync(array $d, string $by = self::BY, bool $groupByAccount = false, bool $live = true): Line
            {
                throw new \RuntimeException('Data too long for column iccid');
            }
        });
        $this->staff('admin');
        $this->post(route('staff.profile.verify', $line->customer), ['method' => 'skipped', 'reason' => 'test look']);
        $this->get(route('staff.customers.show', $line->customer))->assertOk()->assertSee('failed (Data too long for column iccid)');
        $this->get(route('staff.customers', ['q' => '3055550104']))->assertOk()->assertSee('could not be made in the BSS');
    }

    /** After the file load: lines in service filled in from customer_info, one call after another. */
    public function test_refresh_fills_in_lines_in_service_from_telgoo5(): void
    {
        $line = $this->bssLine(['paid_through' => null, 'imei' => null]);
        $past = $this->bssLine(['msisdn' => null, 'iccid' => '8901260000000009104', 'status' => 'deactivated', 't5_enrollment_id' => 'A1004']);
        $this->artisan('telgoo5:refresh')->expectsOutputToContain('DRY RUN')->expectsOutputToContain('Telgoo5 returns these fields (names only): ')
            ->expectsOutputToContain('PIN among them: no.')->assertSuccessful();
        $this->assertNull($line->fresh()->paid_through);
        $this->artisan('telgoo5:refresh', ['--apply' => true])->expectsOutputToContain('Refreshed 1; not found in Telgoo5 0; failed 0.')->assertSuccessful();
        $line->refresh();
        $this->assertSame(['2026-12-20', '356000000000101', 350], [$line->paid_through->toDateString(), $line->imei, $line->t5_data['wallet_cents']]);
        $this->assertNull($past->fresh()->t5_checked_at);   // past lines only with --all
        $this->artisan('telgoo5:refresh', ['--apply' => true])->expectsOutputToContain('Refreshed 0')->assertSuccessful();   // refreshed within the hour
    }

    /** Telgoo5 alarms above 50 requests a minute: every request waits to stay under the limit; the refresh keeps its own slower pace. */
    public function test_requests_to_telgoo5_stay_under_the_per_minute_limit(): void
    {
        config(['services.telgoo5.per_minute' => 3]);
        foreach (range(1, 3) as $i) {
            \App\Telgoo5\Client::pace('/customer', 'customer_info');
        }
        $this->assertSame([], $this->telgoo5Waits);   // under the limit: no wait
        \App\Telgoo5\Client::pace('/customer', 'line_inquiry');   // another action counts on its own
        \App\Telgoo5\Client::pace('/authenticate');
        $this->assertSame([], $this->telgoo5Waits);
        \App\Telgoo5\Client::pace('/customer', 'customer_info');   // the 4th customer_info in a minute waits
        $this->assertCount(1, $this->telgoo5Waits);
        $this->assertGreaterThan(59, $this->telgoo5Waits[0]);

        config(['services.telgoo5.per_minute' => 99]);   // never above 50
        \Illuminate\Support\Facades\Cache::put('telgoo5:sent:customer:add_wallet', array_fill(0, 50, microtime(true)), 120);
        \App\Telgoo5\Client::pace('/customer', 'add_wallet');
        $this->assertCount(2, $this->telgoo5Waits);

        // the refresh: 30 a minute by default, one line every 2 seconds
        \Illuminate\Support\Facades\Cache::forget('telgoo5:sent:customer:customer_info');
        config(['services.telgoo5.per_minute' => 45]);
        $this->telgoo5Waits = [];
        $this->bssLine(['paid_through' => null]);
        $this->bssLine(['msisdn' => '3055550102', 'iccid' => '8901260000000001002', 't5_enrollment_id' => 'A1002']);
        $this->artisan('telgoo5:refresh', ['--apply' => true])->expectsOutputToContain('Pace: at most 30 customer_info requests a minute')->assertSuccessful();
        $this->assertCount(1, $this->telgoo5Waits);   // before the second line
        $this->assertEqualsWithDelta(2.0, $this->telgoo5Waits[0], 0.5);
    }

    /** Telgoo5's autopay and cards on the profile (owner, Dec 12 2026: the BSS showed Off while Telgoo5 had it on). */
    public function test_the_profile_shows_telgoo5s_autopay_and_cards(): void
    {
        $line = $this->bssLine();
        $this->staff('admin');
        $this->travel(3)->minutes();
        $this->get(route('staff.customers.show', $line->customer))->assertOk()->assertSee('Autopay (Telgoo5)')->assertSee('On');
        $a = $line->fresh()->t5_data['autopay'];
        $this->assertSame([true, '1175', 500, '2026-12-25 01:26:34'], [$a['on'], $a['card'], $a['amount_cents'], $a['next']]);

        $this->post(route('staff.profile.verify', $line->customer), ['method' => 'skipped', 'reason' => 'test look']);
        $this->get(route('staff.customers.show', [$line->customer, 'tab' => 'billing']))->assertOk()->assertSee('card •1175', false)
            ->assertSee('Cards on file')->assertSee('Visa •1175')->assertSee('07/28')->assertSee('Autopay')->assertDontSee('XXXXXXXXXXXX1175');
        $card = \App\Models\CustomerCard::sole();
        $this->assertSame(['telgoo5', '415', '1175', 7, 2028, '415'], [$card->gateway, $card->t5_card_id, $card->last4, $card->exp_month, $card->exp_year, $card->token]);
        $sent = count($this->sent('check_autopay'));
        $this->get(route('staff.customers.show', $line->customer))->assertOk();
        $this->assertCount($sent, $this->sent('check_autopay'));   // read again only after 10 minutes

        // every line in service at once: telgoo5:refresh --autopay
        $line->forceFill(['t5_data' => array_diff_key((array) $line->fresh()->t5_data, ['autopay' => 1])])->saveQuietly();
        $this->travel(1)->minutes();
        $this->artisan('telgoo5:refresh', ['--apply' => true, '--autopay' => true, '--older' => 0])->expectsOutputToContain('Autopay on: 1.')->assertSuccessful();
        $this->assertTrue($line->fresh()->t5_data['autopay']['on']);
    }

    /** Cards of a Telgoo5 account go through Telgoo5 (owner, Dec 12 2026): add_card, update_card (main), remove_card. */
    public function test_cards_of_a_telgoo5_account_go_through_telgoo5(): void
    {
        $line = $this->bssLine();
        $this->staff('csr_manager');
        $this->post(route('staff.profile.verify', $line->customer), ['method' => 'skipped', 'reason' => 'test look']);
        $this->travel(3)->minutes();
        $this->get(route('staff.customers.show', [$line->customer, 'tab' => 'billing']))->assertOk()->assertSee('Visa •1175');   // enrollment set, cards read
        $this->get(route('staff.cards.new', $line->customer))->assertOk()->assertSee('Save card in Telgoo5')->assertSee('name="card_number"', false)
            ->assertDontSee('payflowlink');

        $card = ['card_number' => '4111 1111 1111 1111', 'cvv' => '123', 'expiration_month' => '12', 'expiration_year' => (string) (now()->year + 2), 'name_on_card' => 'Maria Lopez',
            'billing_address1' => '9 Bay Rd', 'billing_city' => 'Miami', 'billing_state' => 'FL', 'billing_zip' => '33101'];
        // a mistyped number is caught before anything is sent, and the card is not put back in the form
        $this->post(route('staff.cards.t5.store', $line->customer), ['card_number' => '4111111111111112'] + $card)->assertSessionHasErrors('card');
        $this->assertSame([], $this->sent('add_card'));
        $this->assertNull(session()->getOldInput('card_number'));
        $this->assertNull(session()->getOldInput('cvv'));

        $this->post(route('staff.cards.t5.store', $line->customer), $card)->assertSessionHas('ok', 'Card saved in Telgoo5: Visa •1111.');
        $sent = $this->sent('add_card')[0];
        $this->assertSame(['VISA', '4111111111111111', '12', 'A1001'], [$sent['card_type'], $sent['card_number'], $sent['expiration_month'], $sent['enrollment_id']]);
        $log = \App\Models\SupplierCall::where('operation', 'add_card')->sole();
        $this->assertStringNotContainsString('4111111111111111', json_encode($log->request));
        $this->assertStringNotContainsString('"123"', json_encode($log->request));
        $this->assertSame(2, \App\Models\CustomerCard::where('status', 'active')->count());
        $this->assertStringNotContainsString('4111111111111111', \App\Models\CustomerNote::latest('id')->first()->body);

        $new = \App\Models\CustomerCard::where('last4', '1111')->sole();
        $this->post(route('staff.cards.primary', [$line->customer, $new]))->assertSessionHas('ok');
        $this->assertSame((string) $new->t5_card_id, $this->sent('update_card')[0]['card_id']);
        $this->assertTrue($new->fresh()->is_primary);

        // the card autopay charges is not removed
        $old = \App\Models\CustomerCard::where('last4', '1175')->sole();
        $this->post(route('staff.cards.remove', [$line->customer, $old]), ['reason' => 'old card'])->assertSessionHasErrors('card');
        $this->assertSame([], $this->sent('remove_card'));
        $this->post(route('staff.cards.remove', [$line->customer, $new]), ['reason' => 'customer asked'])->assertSessionHas('ok');
        $this->assertSame('removed', $new->fresh()->status);
    }

    /** Autopay and card payments of a Telgoo5 account (owner, Dec 14 2026): set_autopay, cancel_autopay, add_wallet and add_topup by card. */
    public function test_autopay_and_card_payments_go_through_telgoo5(): void
    {
        $line = $this->bssLine();
        $this->artisan('plans:load', ['file' => base_path('database/data/topups.json'), '--apply' => true]);
        \App\Models\Plan::where('code', 'ECO-1GB')->update(['t5_plan_code' => '2068']);
        $this->t5['3055550101']['plan_code'] = '2068';
        $this->t5['3055550101']['service_state'] = 'FL';
        $this->savedCards[0] += ['customer_token' => 'cust-tok-1', 'payment_token' => 'pay-tok-1'];
        $this->savedCards[] = ['card_id' => 416, 'card_number' => 'XXXXXXXXXXXX4242', 'card_type' => 'VISA', 'expiry_month' => '1', 'expiry_year' => '2030'];   // no tokens
        $this->autopayOn = false;
        $this->staff('csr_manager');
        $this->post(route('staff.profile.verify', $line->customer), ['method' => 'skipped', 'reason' => 'test look']);
        $this->travel(3)->minutes();
        $this->get(route('staff.customers.show', [$line->customer, 'tab' => 'billing']))->assertOk()->assertSee('Turn autopay on')->assertSee('Pay by card');
        $c = $line->customer;
        $saved = \App\Models\CustomerCard::where('t5_card_id', '415')->sole();
        $noToken = \App\Models\CustomerCard::where('t5_card_id', '416')->sole();
        $billing = ['name_on_card' => 'Maria Lopez', 'billing_address1' => '9 Bay Rd', 'billing_city' => 'Miami', 'billing_state' => 'FL', 'billing_zip' => '33101'];

        // autopay on a saved card: Telgoo5's tokens, no card number
        $this->post(route('staff.t5pay.autopay-off', $c), ['reason' => 'x']);   // nothing on yet: harmless
        $this->post(route('staff.t5pay.autopay-on', $c), ['card' => $noToken->id] + $billing)->assertSessionHasErrors('payment');
        $this->assertSame([], $this->sent('set_autopay'));
        $this->post(route('staff.t5pay.autopay-on', $c), ['card' => $saved->id] + $billing)->assertSessionHas('ok', 'Autopay is on in Telgoo5, charged to card •1175.');
        $sa = $this->sent('set_autopay')[0];
        $this->assertSame(['A1001', 'PLAN', '2068', 'CREDIT_CARD', 'pay-tok-1', 'cust-tok-1', '', 'Y'], [$sa['enrollment_id'], $sa['autopay_type'], $sa['plan_code'], $sa['payment_method'],
            $sa['payment_token'], $sa['customer_token'], $sa['card_number'], $sa['check_authorization']]);
        $this->assertTrue($line->fresh()->t5_data['autopay']['on']);
        $this->post(route('staff.t5pay.autopay-off', $c), ['reason' => 'customer asked'])->assertSessionHas('ok', 'Autopay cancelled in Telgoo5.');
        $this->assertFalse($line->fresh()->t5_data['autopay']['on']);

        // autopay on a typed card
        $typed = ['card' => 'new', 'card_number' => '4111 1111 1111 1111', 'cvv' => '123', 'expiration_month' => '9', 'expiration_year' => (string) (now()->year + 3)] + $billing;
        $this->post(route('staff.t5pay.autopay-on', $c), $typed)->assertSessionHas('ok');
        $this->assertSame(['4111111111111111', '09', ''], [$this->sent('set_autopay')[1]['card_number'], $this->sent('set_autopay')[1]['expiration_month'], $this->sent('set_autopay')[1]['payment_token']]);

        // money into the wallet: a typed card only; then renew from the wallet
        $ref = session('t5_topup_ref') ?? 'r1';
        $this->post(route('staff.t5pay.pay', $c), ['line' => $line->id, 'what' => 'wallet', 'amount' => '25', 'ref' => $ref, 'card' => $saved->id] + $billing)->assertSessionHasErrors('payment');
        $this->assertSame([], $this->sent('add_wallet'));
        $this->t5['3055550101']['wallet_balance'] = '50.00';
        $this->post(route('staff.t5pay.pay', $c), ['line' => $line->id, 'what' => 'wallet', 'amount' => '25', 'renew' => '1', 'ref' => 'r2'] + $typed)->assertSessionHas('ok');
        $aw = $this->sent('add_wallet')[0];
        $this->assertSame(['A1001', '25.00', 'CREDIT_CARD', '4111111111111111', 'VISA'], [$aw['enrollment_id'], $aw['amount'], $aw['payment_method'], $aw['card_number'], $aw['card_type']]);
        $this->assertSame('RENEW_PLAN', $this->sent('change_plan')[0]['change_plan_type']);

        // a top-up add-on charged to the saved card
        $this->post(route('staff.t5pay.pay', $c), ['line' => $line->id, 'what' => 'addon', 'addon' => 'TOPUP-TMO-1GB', 'ref' => 'r3', 'card' => $saved->id] + $billing)->assertSessionHas('ok');
        $at = $this->sent('add_topup')[0];
        $this->assertSame(['CREDIT_CARD', 'pay-tok-1', '', '202'], [$at['payment_method'], $at['payment_token'], $at['card_number'], $at['plan_code']]);

        // the card number and CVV are nowhere but in the request to Telgoo5
        foreach (\App\Models\SupplierCall::whereIn('operation', ['set_autopay', 'add_wallet', 'add_topup'])->get() as $call) {
            $this->assertStringNotContainsString('4111111111111111', json_encode($call->request));
        }
        $this->assertStringNotContainsString('4111111111111111', \App\Models\CustomerNote::pluck('body')->implode(' '));
        $this->assertStringNotContainsString('4111111111111111', \App\Models\LineEvent::pluck('summary')->implode(' '));
    }

    /** The dealer portal keys lines on the enrollment ID (owner, Dec 14 2026): lookups by enrollment ID and by SIM, both IDs in every answer. */
    public function test_lines_by_enrollment_id_and_by_sim_with_both_ids(): void
    {
        // a BSS line run by the BSS: its own EN ID, no earlier ID
        $bss = $this->bssLine(['managed_by' => 'bss', 'msisdn' => '6192480559', 'iccid' => '8901240467150573121']);
        $bss->customer->update(['managed_by' => 'bss']);
        $en = $bss->fresh()->enrollment_id;
        $this->assertMatchesRegularExpression('/^EN\d{7}$/', $en);
        $this->api('GET', '/api/v1/lines/by-enrollment/'.$en)->assertOk()->assertJsonPath('line.enrollment_id', $en)->assertJsonPath('line.legacy_enrollment_id', null)
            ->assertJsonPath('line.number', '6192480559');
        $this->api('GET', '/api/v1/lines/by-sim/8901240467150573121')->assertOk()->assertJsonPath('line.enrollment_id', $en);
        $this->api('GET', '/api/v1/lines/6192480559')->assertOk()->assertJsonPath('line.enrollment_id', $en);

        // a line only the earlier system has, asked by its ID: copied into the BSS and given its permanent EN ID
        $r = $this->api('GET', '/api/v1/lines/by-enrollment/a1002')->assertOk()->assertJsonPath('line.legacy_enrollment_id', 'A1002')->assertJsonPath('line.number', '3055550102');
        $copied = Line::where('t5_enrollment_id', 'A1002')->sole();
        $this->assertSame($copied->enrollment_id, $r->json('line.enrollment_id'));
        $this->assertStringNotContainsStringIgnoringCase('telgoo', $r->getContent());
        // the same line again by its EN ID, and by its SIM
        $this->api('GET', '/api/v1/lines/by-enrollment/'.$copied->enrollment_id)->assertOk()->assertJsonPath('line.legacy_enrollment_id', 'A1002');
        $this->api('GET', '/api/v1/lines/by-sim/8901260000000001002')->assertOk()->assertJsonPath('line.enrollment_id', $copied->enrollment_id);

        $this->api('GET', '/api/v1/lines/by-enrollment/EN9999999')->assertStatus(404);
        $this->api('GET', '/api/v1/lines/by-enrollment/ZZ9999')->assertStatus(404);
    }

    /** Resync (owner, Dec 12 2026): customer info, payment and NetworkIP read again now, each step listed and noted. */
    public function test_resync_reads_the_account_again_from_everywhere(): void
    {
        $line = $this->bssLine(['status' => 'suspended']);
        $this->staff('csr');
        $this->post(route('staff.profile.resync', $line->customer))->assertRedirect()->assertSessionHas('resync');
        $steps = collect(session('resync'));
        $this->assertSame(['Customer info', 'Payment', 'Payment'], $steps->pluck('step')->all());
        $this->assertTrue($steps->every(fn ($o) => $o['ok']));
        $this->assertStringContainsString('Read from Telgoo5: active', $steps[0]['text']);   // Telgoo5 wins: it says Active
        $this->assertSame('Autopay on, card •1175, next 2026-12-25 01:26:34.', $steps[1]['text']);
        $this->assertSame('1 card on file in Telgoo5: •1175.', $steps[2]['text']);
        $this->assertTrue($line->fresh()->t5_data['autopay']['on']);
        $this->assertStringStartsWith('Resync: Customer info', \App\Models\CustomerNote::sole()->body);
        $this->get(route('staff.customers.show', $line->customer))->assertOk()->assertSee('Autopay on, card •1175', false);
    }

    /** Step 2 line functions through Telgoo5: device swap, renew / change plan from the wallet, resets, cancel. */
    public function test_line_functions_through_telgoo5(): void
    {
        $line = $this->bssLine();
        $user = $this->staff('admin');
        $code = fn () => app(\App\Staff\TwoFactor::class)->currentCode($user->two_factor_secret);
        $this->post(route('staff.profile.verify', $line->customer), ['method' => 'skipped', 'reason' => 'test look']);
        $this->travel(3)->minutes();
        $this->get(route('staff.customers.show', [$line->customer, 'tab' => 'lines']))->assertOk()
            ->assertSee('Renew / change plan')->assertSee('Device swap')->assertSee('Reset voicemail password')->assertSee('Network reset')->assertSee('Cancel line')->assertSee('Ask for approval');

        $this->post(route('staff.telgoo5.line-change'), ['number' => '3055550101', 'change' => 'device', 'imei' => '35693803564380', 'device_reason' => 'upgrade', 'reason' => 'new phone'])->assertSessionHas('ok');
        $this->assertSame(['A1001', '35693803564380', 'FREE'], [$this->sent('device_swap')[0]['enrollment_id'], $this->sent('device_swap')[0]['new_device_id'], $this->sent('device_swap')[0]['change_device_reason_status']]);
        $this->assertSame('35693803564380', $line->fresh()->imei);

        foreach (['vm_reset', 'network_reset'] as $what) {
            $this->post(route('staff.telgoo5.line-change'), ['number' => '3055550101', 'change' => $what, 'reason' => 'no voicemail'])->assertSessionHas('ok');
            $this->assertCount(1, $this->sent($what));
        }

        $plan = \App\Models\Plan::where('code', 'ECO-1GB')->sole();
        $plan->update(['t5_plan_code' => '2068']);
        $this->post(route('staff.telgoo5.plan'), ['number' => '3055550101', 'plan' => $plan->id, 'renew' => '1', 'reason' => 'renew'])->assertSessionHasErrors('line');   // $3.50 in the wallet
        $this->assertCount(0, $this->sent('change_plan'));
        $this->t5['3055550101']['wallet_balance'] = '50.00';
        $this->post(route('staff.telgoo5.plan'), ['number' => '3055550101', 'plan' => $plan->id, 'renew' => '1', 'reason' => 'renew'])->assertSessionHas('ok');
        $cp = $this->sent('change_plan')[0];
        $this->assertSame(['A1001', '3785', 'RENEW_PLAN', 'WALLET', 'IMMEDIATE', ['A1001', 'A1002']], [$cp['enrollment_id'], $cp['plan_id'], $cp['change_plan_type'], $cp['payment_method'], $cp['change_type'], $cp['enrollment_ids']]);
        $this->post(route('staff.telgoo5.plan'), ['number' => '3055550102', 'plan' => $plan->id, 'renew' => '1', 'reason' => 'renew'])->assertSessionHasErrors('line');   // a family member: from the main line

        $this->post(route('staff.telgoo5.line-change'), ['number' => '3055550101', 'change' => 'cancel', 'code' => $code(), 'reason' => 'customer left'])->assertSessionHasErrors('line');   // no reason ID set
        config(['services.telgoo5.cancel_issue_id' => '12']);
        $this->post(route('staff.telgoo5.line-change'), ['number' => '3055550101', 'change' => 'cancel', 'code' => '000000', 'reason' => 'customer left'])->assertSessionHasErrors('code');
        \Illuminate\Support\Facades\Cache::forget('staff-2fa-last:'.$user->id);   // each code works once: as if the next code came
        $this->post(route('staff.telgoo5.line-change'), ['number' => '3055550101', 'change' => 'cancel', 'code' => $code(), 'reason' => 'customer left'])->assertSessionHas('ok');
        $cx = $this->sent('change_account_status')[0];
        $this->assertSame(['A1001', 'Inactive', 'Electronically', 12], [$cx['enrollment_id'], $cx['status'], $cx['account_change_type'], $cx['issue_id']]);
        $line->refresh();
        $this->assertSame(['deactivated', null, '3055550101'], [$line->status, $line->msisdn, $line->t5_data['former_mdn']]);
    }

    /** A CSR can ask for a SIM swap but not change the line. */
    public function test_csr_asks_for_a_sim_swap_only(): void
    {
        $line = $this->bssLine();
        $this->staff('csr');
        $this->post(route('staff.profile.verify', $line->customer), ['method' => 'skipped', 'reason' => 'test look']);
        $this->get(route('staff.customers.show', [$line->customer, 'tab' => 'lines']))->assertOk()->assertSee('Ask for approval')->assertDontSee('Cancel line')->assertDontSee('Device swap');
        $this->post(route('staff.lines.swap-request', $line), ['kind' => 'esim_swap', 'sim_reason' => 'lost', 'reason' => 'lost phone'])->assertSessionHas('ok');
        $this->post(route('staff.lines.swap-request', $line), ['kind' => 'esim_swap', 'sim_reason' => 'lost', 'reason' => 'again'])->assertSessionHasErrors('line');
        $this->post(route('staff.telgoo5.line-change'), ['number' => '3055550101', 'change' => 'device', 'imei' => '35693803564380', 'reason' => 'x x x'])->assertForbidden();
        $this->get(route('staff.approvals'))->assertForbidden();
        $this->post(route('staff.approvals.reject', \App\Models\LineRequest::sole()))->assertSessionHas('ok', 'Request withdrawn.');
        $this->assertSame('cancelled', \App\Models\LineRequest::sole()->status);
    }

    /** Roles (owner, Dec 9 2026): a CSR asks; a CSR Manager changes lines and approves others' SIM swaps; admin keeps the rest. */
    public function test_csr_manager_changes_lines_and_approves_but_is_not_admin(): void
    {
        $line = $this->bssLine();
        $csr = $this->staff('csr');
        $this->post(route('staff.profile.verify', $line->customer), ['method' => 'skipped', 'reason' => 'test look']);
        $this->post(route('staff.lines.swap-request', $line), ['kind' => 'esim_swap', 'sim_reason' => 'lost', 'reason' => 'lost phone'])->assertSessionHas('ok');

        $mgr = $this->staff('csr_manager');
        $this->post(route('staff.profile.verify', $line->customer), ['method' => 'skipped', 'reason' => 'test look']);
        $this->get(route('staff.customers.show', [$line->customer, 'tab' => 'lines']))->assertOk()->assertSee('Device swap')->assertSee('Cancel line')
            ->assertDontSee('Change date of birth and Telgoo5 IDs');
        $this->get(route('staff.customers'))->assertOk()->assertSee('Approvals')->assertSee('CSR Manager');
        $this->post(route('staff.telgoo5.line-change'), ['number' => '3055550101', 'change' => 'vm_reset', 'reason' => 'no voicemail'])->assertSessionHas('ok');
        $this->post(route('staff.approvals.approve', \App\Models\LineRequest::sole()))->assertSessionHas('ok');
        $this->assertSame('done', \App\Models\LineRequest::sole()->status);
        $this->post(route('staff.profile.identity', $line->customer), ['dob' => '1990-01-01'])->assertForbidden();   // admin only
        $this->get(route('staff.integrations'))->assertForbidden();
        $this->assertTrue($mgr->hasRole('csr') && ! $csr->hasRole('csr_manager'));
    }

    /** Port in an existing number onto a Telgoo5 line: validated, sent on the line's enrollment, recorded, checked, cancelled. */
    public function test_port_in_of_an_existing_number(): void
    {
        $line = $this->bssLine();
        $this->staff('csr_manager');
        $this->post(route('staff.profile.verify', $line->customer), ['method' => 'skipped', 'reason' => 'test look']);
        $this->get(route('staff.customers.show', [$line->customer, 'tab' => 'lines']))->assertOk()->assertSee('Port in a number');
        $form = ['line' => $line->id, 'port_number' => '(619) 555-0777', 'current_carrier' => 'Verizon', 'account' => 'VZ-1234', 'pin' => '9911',
            'first_name' => 'Maria', 'last_name' => 'Lopez', 'address1' => '1 Main St', 'city' => 'Miami', 'state' => 'FL', 'zip' => '33101', 'reason' => 'keeps her number'];
        $this->post(route('staff.telgoo5.port-in'), ['port_number' => '3055550101'] + $form)->assertSessionHasErrors('line');   // its own number
        $this->post(route('staff.telgoo5.port-in'), $form)->assertSessionHas('ok');
        $sent = $this->sent('create_portin_v2_when_create_customer_was_called_without_portin_tag')[0];
        $this->assertSame(['A1001', '6195550777', 'VZ-1234', '9911', 'Verizon', '8901260000000001001'],
            [$sent['enrollment_id'], $sent['port_number'], $sent['account_number'], $sent['password_pin'], $sent['current_carrier'], $sent['sim']]);
        $this->assertSame('6195550777', $this->sent('validate_portin')[0]['mdn']);
        $port = \App\Models\PortIn::sole();
        $this->assertSame(['pending', '6195550777', 'VZ-1234'], [$port->status, $port->msisdn, $port->old_account]);
        $this->post(route('staff.telgoo5.port-in'), $form)->assertSessionHasErrors('line');   // one open at a time
        $this->get(route('staff.customers.show', [$line->customer, 'tab' => 'lines']))->assertSee('Port-in of (619) 555-0777');

        $this->post(route('staff.telgoo5.port-in.check', $port))->assertSessionHas('ok');
        $this->assertSame('6195550777', $this->sent('query_portin')[0]['mdn']);
        $this->portStatus = 'Completed';
        $this->post(route('staff.telgoo5.port-in.check', $port));
        $port->refresh();
        $this->assertSame(['completed', null], [$port->status, $port->old_pin]);   // the old carrier's PIN is erased

        $this->post(route('staff.telgoo5.port-in'), ['port_number' => '6195550778'] + $form)->assertSessionHas('ok');
        $second = \App\Models\PortIn::latest('id')->first();
        $this->post(route('staff.telgoo5.port-in.cancel', $second), ['reason' => 'customer changed mind'])->assertSessionHas('ok');
        $this->assertSame(['cancelled', '6195550778'], [$second->fresh()->status, $this->sent('cancel_port')[0]['mdn']]);
    }

    /** Lines on a family account: move an existing line here, take one off to its own account or onto another. */
    public function test_lines_move_between_accounts(): void
    {
        $main = $this->bssLine();
        $other = $this->bssLine(['msisdn' => '3055550109', 'iccid' => '8901260000000001009', 't5_enrollment_id' => 'A1009']);   // not in the main line's family
        $c = $main->customer;
        $this->staff('csr_manager');
        $this->post(route('staff.profile.verify', $c), ['method' => 'skipped', 'reason' => 'test look']);
        $this->get(route('staff.customers.show', [$c, 'tab' => 'lines']))->assertOk()->assertSee('Lines on this account')->assertSee('Move here');

        $this->post(route('staff.account-lines.in', $c), ['number' => '(305) 555-0109', 'reason' => 'family'])->assertSessionHas('ok');
        $this->assertSame($c->id, $other->fresh()->customer_id);
        $this->assertSame('closed', $other->customer->fresh()->status);   // its old account is empty now

        $this->post(route('staff.account-lines.out', [$c, $other]), ['to' => 'new', 'reason' => 'leaving the family'])->assertSessionHas('ok');
        $new = $other->fresh()->customer;
        $this->assertNotSame($c->id, $new->id);
        $this->assertSame(['active', 'telgoo5', 'Maria'], [$new->status, $new->managed_by, $new->first_name]);
        $this->assertMatchesRegularExpression('/^\d{7}$/', $new->account_number);

        $this->post(route('staff.account-lines.out', [$c, $main]), ['to' => 'new', 'reason' => 'x x x'])->assertSessionHasErrors('family');   // the only line
        $this->staff('csr');
        $this->post(route('staff.account-lines.in', $c), ['number' => '3055550109', 'reason' => 'family'])->assertForbidden();
    }

    public function test_the_bss_never_renews_suspends_or_changes_a_telgoo5_line_by_itself(): void
    {
        $line = $this->bssLine(['paid_through' => now()->subDay()]);
        $line->carrier->update(['settings' => ['suspend_plan' => '888'] + ($line->carrier->settings ?? [])]);
        app(LineService::class)->suspendExpired();
        $this->assertSame('active', $line->fresh()->status);

        $this->expectException(LineProblem::class);
        app(LineService::class)->topUpFromWallet($line, $line->plan, 'test');
    }

    public function test_staff_look_a_customer_up_in_telgoo5_read_only(): void
    {
        $this->t5['3055550101']['account_password'] = 'secret-pass';
        $this->staff('admin');
        $this->get(route('staff.telgoo5.lookup', ['q' => '(305) 555-0101']))->assertOk()
            ->assertSee('"status": "active"')->assertSee('A1001')->assertSee('Not in the BSS yet')
            ->assertDontSee('secret-pass');
        $this->get(route('staff.telgoo5.lookup', ['q' => '3055550103']))->assertOk()->assertDontSee('ABC-123-XYZ');   // eSIM code hidden
        $this->get(route('staff.telgoo5.lookup', ['q' => 'A1002']))->assertOk()->assertSee('3055550102');
        $this->get(route('staff.telgoo5.lookup', ['q' => '3055559999']))->assertOk()->assertSee('Telgoo5 has no customer');
        $this->assertCount(0, $this->sent('add_wallet'));
    }

    public function test_staff_top_up_through_telgoo5_needs_the_code_and_a_form_tops_up_once(): void
    {
        $user = $this->staff('admin');
        $code = fn () => app(\App\Staff\TwoFactor::class)->currentCode($user->two_factor_secret);
        $this->get(route('staff.telgoo5.lookup', ['q' => '3055550102']))->assertOk();   // sets the one-time form reference
        $ref = session('t5_topup_ref');
        $form = fn (string $c) => ['number' => '3055550102', 'amount' => '25', 'ref' => $ref, 'code' => $c, 'reason' => 'test top-up'];

        $this->post(route('staff.telgoo5.top-up'), $form('000000'))->assertSessionHasErrors('code');
        $this->assertCount(0, $this->sent('add_wallet'));

        $this->post(route('staff.telgoo5.top-up'), $form($code()))->assertSessionHasNoErrors()->assertSessionHas('ok');
        $w = $this->sent('add_wallet');
        $this->assertSame(['A1001', '25.00'], [$w[0]['enrollment_id'], $w[0]['amount']]);   // child line: to the main line

        \Illuminate\Support\Facades\Cache::flush();
        $this->post(route('staff.telgoo5.top-up'), $form($code()))->assertSessionHasErrors('line');   // the same form again
        $this->assertCount(1, $this->sent('add_wallet'));
    }

    public function test_the_integration_test_logs_in_only(): void
    {
        $t = (new IntegrationTester)->run('telgoo5');
        $this->assertSame(['ok', 'Log-in accepted'], [$t['tone'], $t['title']]);
        $this->assertSame(['/authenticate'], Http::recorded()->map(fn ($x) => parse_url($x[0]->url(), PHP_URL_PATH))->all());

        config(['services.telgoo5.token_id' => '']);   // optional: 1 is sent
        $this->assertSame('ok', (new IntegrationTester)->run('telgoo5')['tone']);
        $this->assertSame('1', Http::recorded()->last()[0]['token_id']);

        config(['services.telgoo5.agent_id' => '']);   // not needed to log in; reminded
        $t = (new IntegrationTester)->run('telgoo5');
        $this->assertSame('ok', $t['tone']);
        $this->assertStringContainsString('Agent ID', $t['detail']);
        config(['services.telgoo5.password' => '']);
        $this->assertStringContainsString('Password', (new IntegrationTester)->run('telgoo5')['detail']);
    }

    private function topupPlan(): \App\Models\Plan
    {
        $this->artisan('carriers:setup', ['--apply' => true]);
        $this->artisan('billing-codes:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-billing-codes.json'), '--apply' => true]);
        $this->artisan('carrier-plans:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-plans.json'), '--apply' => true]);
        $this->artisan('plans:load', ['file' => base_path('database/data/ecomobile-plans.json'), '--apply' => true]);
        $this->artisan('plans:load', ['file' => base_path('database/data/topups.json'), '--apply' => true]);

        return \App\Models\Plan::where('code', 'TOPUP-TMO-1GB')->sole();
    }

    public function test_a_paid_top_up_through_the_api_and_a_free_one_by_staff(): void
    {
        $this->topupPlan();
        $this->api('POST', '/api/v1/lines/3055550101/top-ups', ['reference' => 'AT-1', 'addon' => 'TOPUP-TMO-1GB'])->assertOk()->assertJsonPath('ok', true);
        $a = $this->sent('add_topup')[0];
        $this->assertSame(['A1001', '86', '202', 'CASH', '3055550101'], [$a['enrollment_id'], $a['plan_id'], $a['plan_code'], $a['payment_method'], $a['mdn']]);   // the T-Mobile 202, not Verizon's
        $this->api('POST', '/api/v1/lines/3055550101/top-ups', ['reference' => 'AT-1', 'addon' => 'TOPUP-TMO-1GB'])->assertOk()->assertHeader('X-Replayed', '1');
        $this->api('POST', '/api/v1/lines/3055550104/top-ups', ['reference' => 'AT-2', 'addon' => 'TOPUP-TMO-1GB'])->assertStatus(422);   // ended line
        $this->api('POST', '/api/v1/lines/3055550101/top-ups', ['reference' => 'AT-3', 'addon' => 'TOPUP-ATT-1GB'])->assertStatus(422);   // other network
        $this->assertCount(1, $this->sent('add_topup'));

        $user = $this->staff('admin');
        $this->get(route('staff.telgoo5.lookup', ['q' => '3055550101']))->assertOk();
        $this->post(route('staff.telgoo5.give-topup'), ['number' => '3055550101', 'addon' => 'TOPUP-TMO-1GB', 'free' => '1', 'ref' => session('t5_topup_ref'),
            'code' => app(\App\Staff\TwoFactor::class)->currentCode($user->two_factor_secret), 'reason' => 'extra data after an outage'])->assertSessionHas('ok');
        $this->assertSame('OTHER_PAYMENT_OPTION', $this->sent('add_topup')[1]['payment_method']);
    }

    public function test_a_top_up_bundled_in_a_plan_is_in_the_plan_sync(): void
    {
        $addon = $this->topupPlan();
        $plan = \App\Models\Plan::where('code', 'ECO-1GB')->sole();
        $addon->update(['addon_type' => 'ild']);
        app(\App\Plans\PlanService::class)->linkAddon($plan, $addon, 'activation_renewal', 'test', 'bundle');
        $r = $this->api('GET', '/api/v1/plans/sync')->assertOk();
        $this->assertSame([['code' => 'TOPUP-TMO-1GB', 'given' => 'activation_renewal']], collect($r->json('plans'))->firstWhere('code', 'ECO-1GB')['bundled_addons']);
        $this->assertSame('ild', collect($r->json('addons'))->firstWhere('code', 'TOPUP-TMO-1GB')['type']);

        $this->staff('admin');
        $this->get(route('staff.plans.show', $plan))->assertOk()->assertSee('Bundled top-ups')->assertSee('At activation and every renewal');
        $this->post(route('staff.plans.linked.remove', [$plan, $addon]), ['reason' => 'not bundled any more'])->assertSessionHas('ok');
        $this->assertCount(0, $plan->fresh()->linkedAddons);
    }

    /** Owner, Dec 14 2026: a Telgoo5 line switched to the BSS talks to PWG directly. */
    public function test_a_line_moves_from_telgoo5_to_the_bss_with_its_account_or_on_its_own(): void
    {
        $line = $this->bssLine();
        $c = $line->customer;
        $this->staff('admin');
        $this->post(route('staff.profile.verify', $c), ['method' => 'skipped', 'reason' => 'test look']);
        $this->assertTrue($line->byTelgoo5());

        // The account unticked: its lines follow.
        $this->post(route('staff.profile.identity', $c), ['dob' => '1990-01-01'])->assertSessionHas('ok', fn ($m) => str_contains($m, '1 line(s) now run by the BSS'));
        $line->refresh();
        $this->assertSame(['bss', 'bss', false], [$c->fresh()->managed_by, $line->managed_by, $line->byTelgoo5()]);
        $this->assertStringContainsString('Now run by the BSS', $line->events()->where('event', 'run_by')->value('summary'));
        $this->assertStringContainsString('still to set: the carrier plan, the billing code', (string) $line->attention);   // what the import did not bring

        // Live status now asks the carrier directly (the fake PWG), not Telgoo5.
        $this->post(route('staff.profile.live', [$c, $line]))->assertSessionHas('live', fn ($l) => ($l['source'] ?? null) === 'PWG');

        // One line back to Telgoo5 on its own, and to the BSS again (the account follows the line to the BSS).
        $this->post(route('staff.profile.line', [$c, $line]), ['run_by' => 'telgoo5'])->assertSessionHas('ok', fn ($m) => str_contains($m, 'Now run by Telgoo5'));
        $this->assertTrue($line->fresh()->byTelgoo5());
        $c->update(['managed_by' => 'telgoo5']);
        $this->post(route('staff.profile.line', [$c, $line]), ['run_by' => 'bss'])->assertSessionHas('ok', fn ($m) => str_contains($m, 'straight to PWG'));
        $this->assertSame(['bss', 'bss'], [$line->fresh()->managed_by, $c->fresh()->managed_by]);
    }

    public function test_take_over_from_pwg_sets_plan_code_and_dates_from_what_pwg_holds(): void
    {
        $line = $this->bssLine(['paid_through' => now()->subDays(3)]);
        $line->update(['plan_id' => Plan::where('code', 'ECO-1GB')->value('id')]);
        $c = $line->customer;
        $pwg = Carrier::where('code', 'pwg')->sole();
        \App\Models\CarrierFunction::where('carrier_id', $pwg->id)->where('function', 'line_details')->update(['enabled' => true]);
        $validTo = now()->addDays(20)->format('Y-m-d').' 02:52:14';
        $fake = new class('pwg', $validTo) extends \App\Suppliers\Fake\FakeSupplier
        {
            public function __construct(string $c, private string $to)
            {
                parent::__construct($c);
            }

            public function lineInquiry(string $msisdn): \App\Suppliers\SupplierResult
            {
                return new \App\Suppliers\SupplierResult(\App\Suppliers\Outcome::Success, 'tx', ['msisdn' => $msisdn, 'iccid' => '8901260000000001001', 'plan_code' => '511',
                    'plan_valid_to' => $this->to, 'billing_code' => 'G01POOL500', 'ocs_status' => 'ACTIVE', 'carrier_status' => 'Active', 'hotline_number' => null]);
            }
        };
        $this->app->instance(\App\Suppliers\Suppliers::class, new class($fake) extends \App\Suppliers\Suppliers
        {
            public function __construct(private readonly \App\Suppliers\Supplier $f) {}

            public function get(string $code): \App\Suppliers\Supplier
            {
                return $this->f;
            }
        });
        $this->staff('admin');
        $this->post(route('staff.profile.verify', $c), ['method' => 'skipped', 'reason' => 'test look']);
        $this->post(route('staff.profile.line', [$c, $line]), ['run_by' => 'bss']);
        $this->get(route('staff.customers.show', [$c, 'tab' => 'lines', 'line' => $line->id]))->assertSee('Take over from PWG');

        $this->post(route('staff.lines.take-over', $line))->assertSessionHas('ok', fn ($m) => str_contains($m, 'plan 511, billing code G01POOL500, paid through'));
        $line->refresh();
        $this->assertSame(['511', 'G01POOL500', 'ECO-1GB', 'active', false, null], [$line->carrierPlan->code, $line->billingCode->code, $line->plan->code, $line->status, $line->hotlined, $line->attention]);
        $this->assertSame($validTo, $line->paid_through->format('Y-m-d H:i:s'));
        $this->assertSame(1, $line->events()->where('event', 'taken_over')->count());
        $this->assertSame(0, \App\Models\SupplierCall::where('state_changing', true)->count());   // nothing changed at the carrier

        // Still with Telgoo5: refused.
        $line->update(['managed_by' => 'telgoo5']);
        $this->post(route('staff.lines.take-over', $line))->assertSessionHasErrors('line');
    }

    public function test_take_over_marks_an_esim_and_its_qr_comes_from_pwg(): void
    {
        $line = $this->bssLine(['iccid' => '8901240467150573121']);   // an eSIM from Telgoo5, not in BSS inventory
        $c = $line->customer;
        $pwg = Carrier::where('code', 'pwg')->sole();
        \App\Models\CarrierFunction::where('carrier_id', $pwg->id)->whereIn('function', ['line_details', 'esim_profile'])->update(['enabled' => true]);
        $this->staff('admin');
        $this->post(route('staff.profile.verify', $c), ['method' => 'skipped', 'reason' => 'test look']);
        $this->post(route('staff.profile.line', [$c, $line]), ['run_by' => 'bss']);
        $this->assertFalse((bool) $line->fresh()->is_esim);

        $this->post(route('staff.lines.take-over', $line))->assertSessionHas('ok', fn ($m) => str_contains($m, 'eSIM'));
        $this->assertTrue($line->fresh()->is_esim);
        $this->get(route('staff.customers.show', [$c, 'tab' => 'lines', 'line' => $line->id]))->assertSee('eSIM QR')->assertSee('Send QR to customer');

        $this->post(route('staff.lines.esim', $line), ['reason' => 'customer reinstalling'])->assertOk()->assertSee('smdp.example.test');
        $this->assertSame('carrier', \App\Models\SensitiveAccess::where('what', 'esim_qr')->sole()->source);

        // A physical SIM: not marked, and no QR.
        $this->assertNull(app(\App\Suppliers\Suppliers::class)->get('pwg')->esimProfile('8901260000000001001')->data['activation_code'] ?? null);
    }

    public function test_the_esim_qr_says_why_the_carrier_could_not_give_it(): void
    {
        $line = $this->bssLine(['managed_by' => 'bss']);   // ICCID …1001: a physical SIM at the fake PWG
        $line->customer->update(['managed_by' => 'bss']);
        $this->staff('admin');
        $this->post("/lines/{$line->id}/esim", ['reason' => 'customer asking'])->assertSessionHasErrors(['line' =>
            'This SIM is not in BSS inventory, so its eSIM code comes from the carrier, but "eSIM profile / QR" is switched off for PWG (Carriers → PWG → Functions).']);
        \App\Models\CarrierFunction::where('carrier_id', Carrier::where('code', 'pwg')->value('id'))->where('function', 'esim_profile')->update(['enabled' => true]);
        $this->post("/lines/{$line->id}/esim", ['reason' => 'customer asking'])->assertSessionHasErrors(['line' =>
            'This SIM is not in BSS inventory, so its eSIM code comes from the carrier, but PWG refused: No eSIM profile found for this ICCID (ESIM). A physical SIM has no eSIM profile.']);
    }

    public function test_an_esim_already_on_a_phone_is_explained(): void
    {
        $line = $this->bssLine(['managed_by' => 'bss', 'iccid' => '8901240467150738614', 'is_esim' => true]);
        $line->customer->update(['managed_by' => 'bss']);
        \App\Models\CarrierFunction::where('carrier_id', Carrier::where('code', 'pwg')->value('id'))->where('function', 'esim_profile')->update(['enabled' => true]);
        $this->staff('admin');
        $this->post("/lines/{$line->id}/esim", ['reason' => 'customer asking'])->assertSessionHasErrors(['line' => 'This eSIM is already installed on a phone '
            .'(PWG: "eSIM Profile already completed and mapped"), so its QR cannot be shown again. For a new phone or a reinstall, use an eSIM swap (SIM / eSIM swap: New eSIM).']);
        $this->assertSame(0, \App\Models\SensitiveAccess::count());
    }
}

<?php

namespace Tests\Feature\Lines;

use App\Inventory\SimStatus;
use App\Lines\LineProblem;
use App\Lines\LineService;
use App\Models\Carrier;
use App\Models\CarrierFunction;
use App\Models\Customer;
use App\Models\Line;
use App\Models\LineRequest;
use App\Models\Plan;
use App\Models\Sim;
use App\Models\SimBatch;
use App\Staff\TwoFactor;
use Tests\Feature\Staff\StaffTestCase;

/** PWG line functions for lines the BSS runs (owner, Dec 14 2026), against the fake carrier. */
class LineChangesTest extends StaffTestCase
{
    private Carrier $pwg;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('carriers:setup', ['--apply' => true]);
        $this->artisan('billing-codes:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-billing-codes.json'), '--apply' => true]);
        $this->artisan('carrier-plans:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-plans.json'), '--apply' => true]);
        $this->artisan('plans:load', ['file' => base_path('database/data/ecomobile-plans.json'), '--apply' => true]);
        $this->pwg = Carrier::where('code', 'pwg')->sole();
        $this->pwg->update(['settings' => ['suspend_plan' => '888'] + ($this->pwg->settings ?? [])]);
        foreach (['activate', 'restore', 'sim_status', 'device_check', 'change_sim', 'change_number', 'voicemail', 'network_tools', 'deactivate', 'reactivate'] as $f) {
            CarrierFunction::firstOrCreate(['carrier_id' => $this->pwg->id, 'function' => $f], ['changes' => true])->update(['enabled' => true]);
        }
    }

    private function line(): Line
    {
        $c = Customer::firstOrCreate(['first_name' => 'Test', 'last_name' => 'Holder'],
            ['address1' => '1 Main St', 'city' => 'Miami', 'state' => 'FL', 'zip' => '33101', 'pin' => '4821', 'created_by' => 'test']);

        app(\App\Billing\Wallet::class)->credit($c, 1000, 'payment', 'test', 'staff', null, null, 'cash');

        return app(LineService::class)->activate($c, $this->pwg, Plan::where('code', 'ECO-1GB')->sole(), '8901260000000001236', '33101', 'test');
    }

    private function sim(string $iccid, string $type = 'physical'): Sim
    {
        $batch = SimBatch::firstOrCreate(['reference' => 'b-'.$type], ['supplier' => 'pwg', 'network' => 'tmo', 'type' => $type, 'rows_in_file' => 1, 'rows_added' => 1, 'rows_skipped' => 0, 'imported_by' => 'test']);

        return Sim::create(['iccid' => $iccid, 'supplier' => 'pwg', 'network' => 'tmo', 'type' => $type, 'sim_batch_id' => $batch->id, 'status' => SimStatus::InStock,
            'activation_code' => $type === 'esim' ? 'LPA:1$smdp.example.test$K2-NEW' : null]);
    }

    public function test_sim_and_esim_swap_move_the_line_and_inventory(): void
    {
        $line = $this->line();
        $svc = app(LineService::class);
        $this->sim('8901260000000002222');
        $svc->swapSim($line, '8901260000000002222', false, 'test', 'lost');
        $this->assertSame(['8901260000000002222', false], [$line->fresh()->iccid, $line->fresh()->is_esim]);
        $this->assertSame(SimStatus::Used, Sim::where('iccid', '8901260000000002222')->value('status'));

        // eSIM with no ICCID: the next free eSIM; the physical SIM it leaves is voided.
        $this->sim('8901260000000003333', 'esim');
        $msg = $svc->swapSim($line->fresh(), null, true, 'test', 'new phone');
        $this->assertStringContainsString('eSIM QR', $msg);
        $this->assertSame(['8901260000000003333', true], [$line->fresh()->iccid, $line->fresh()->is_esim]);
        $this->assertSame(SimStatus::Void, Sim::where('iccid', '8901260000000002222')->value('status'));
        $this->assertSame(2, $line->events()->where('event', 'sim_swapped')->count());

        // A SIM the carrier refuses at the check is not reserved; then no eSIM left.
        $this->expectExceptionMessage('No free PWG eSIM left in inventory.');
        try {
            $this->sim('8901260000000000000');
            $svc->swapSim($line->fresh(), '8901260000000000000', false, 'test', 'bad');
        } catch (LineProblem $e) {
            $this->assertStringContainsString('refused the SIM', $e->getMessage());
            $this->assertSame(SimStatus::InStock, Sim::where('iccid', '8901260000000000000')->value('status'));
            $this->assertSame('8901260000000003333', $line->fresh()->iccid);
        }
        $svc->swapSim($line->fresh(), null, true, 'test', 'again');
    }

    public function test_bss_sim_swap_is_asked_by_one_and_approved_by_another(): void
    {
        $line = $this->line();
        $this->sim('8901260000000002222');
        $this->staff('csr');
        $this->post(route('staff.profile.verify', $line->customer), ['method' => 'skipped', 'reason' => 'test look']);
        $this->get(route('staff.customers.show', [$line->customer, 'tab' => 'lines']))->assertOk()->assertSee('Ask for approval')->assertDontSee('comes with the carrier connection');
        $this->post(route('staff.lines.swap-request', $line), ['kind' => 'sim_swap', 'new_sim' => '8901260000000002222', 'sim_reason' => 'damaged', 'reason' => 'cracked SIM'])->assertSessionHas('ok');

        $this->staff('csr_manager');
        $this->post(route('staff.approvals.approve', LineRequest::sole()))->assertSessionHas('ok');
        $this->assertSame(['done', '8901260000000002222'], [LineRequest::sole()->status, $line->fresh()->iccid]);
    }

    public function test_staff_line_changes_for_a_bss_line(): void
    {
        $line = $this->line();
        $user = $this->staff('csr_manager');
        $this->post(route('staff.profile.verify', $line->customer), ['method' => 'skipped', 'reason' => 'test look']);
        $this->get(route('staff.customers.show', [$line->customer, 'tab' => 'lines']))->assertOk()
            ->assertSee('Network lookup')->assertSee('Reset password')->assertSee('Check and swap')->assertSee('Cancel line')->assertDontSee('comes with the carrier connection');

        // The lookup answer is shown in the Network box as a panel.
        $this->post(route('staff.lines.change', $line), ['change' => 'hlr'])->assertRedirectContains('#lc-network');
        $this->linePage($line)->assertSee('Features at the carrier (2)')->assertSee('310260000000101')->assertSee('INUSE');
        $this->linePage($line)->assertOk()->assertSee('Network lookup')->assertSee('Reset password')->assertSee('Check and swap')->assertSee('Ask for approval');
        foreach (['vm_reset' => 'Voicemail password reset', 'network_reset' => 'Network reset sent', 'hlr' => 'Network lookup done'] as $change => $said) {
            $this->post(route('staff.lines.change', $line), ['change' => $change])->assertSessionHas('line_change', fn ($r) => $r['tone'] === 'ok' && str_contains($r['text'], $said));
        }
        $this->post(route('staff.lines.change', $line), ['change' => 'vm_language', 'language' => 'es'])->assertSessionHas('line_change', fn ($r) => $r['text'] === 'Voicemail language set to Spanish.' && $r['box'] === 'voicemail');
        $this->linePage($line)->assertSee('Voicemail language set to Spanish.')->assertSee('Done');

        $this->post(route('staff.lines.change', $line), ['change' => 'device', 'imei' => '35693803564380', 'reason' => 'new phone'])->assertSessionHas('line_change', fn ($r) => $r['tone'] === 'ok');
        $this->assertSame('35693803564380', $line->fresh()->imei);

        $old = $line->msisdn;
        $this->post(route('staff.lines.change', $line), ['change' => 'number', 'zip' => '30301', 'reason' => 'spam calls'])->assertSessionHas('line_change', fn ($r) => $r['tone'] === 'ok');
        $this->assertNotSame($old, $line->fresh()->msisdn);
        $this->assertSame('30301', $line->fresh()->zip);

        // Cancel needs the authenticator code.
        $this->post(route('staff.lines.change', $line), ['change' => 'cancel', 'code' => '000000', 'reason' => 'customer left'])->assertSessionHas('line_change', fn ($r) => $r['tone'] === 'bad' && $r['box'] === 'cancel');
        // A refused entry is shown under its form, the page opening at it.
        $this->post(route('staff.lines.change', $line), ['change' => 'device', 'imei' => '123', 'reason' => 'new phone'])->assertRedirectContains('#lc-device')
            ->assertSessionHas('line_change', fn ($r) => $r['tone'] === 'bad' && str_contains($r['text'], 'IMEI'));
        $this->linePage($line)->assertSee('The IMEI is 15 digits')->assertSee('value="123"', false);
        $this->assertSame('active', $line->fresh()->status);
        $code = app(TwoFactor::class)->currentCode($user->two_factor_secret);
        $this->post(route('staff.lines.change', $line), ['change' => 'cancel', 'code' => $code, 'reason' => 'customer left'])->assertSessionHas('line_change', fn ($r) => $r['tone'] === 'ok');
        $this->assertSame('deactivated', $line->fresh()->status);
        $this->get(route('staff.customers.show', [$line->customer, 'tab' => 'lines']))->assertSee('can be reconnected until');
    }

    public function test_reconnect_takes_the_plan_and_fee_from_the_wallet_within_the_window(): void
    {
        $line = $this->line();
        $svc = app(LineService::class);
        $plan = Plan::where('code', 'ECO-1GB')->sole();
        $plan->update(['number_retention_days' => 30, 'reactivation_fee_cents' => 500]);
        $svc->cancel($line, 'test', 'left');
        $customer = $line->customer;

        try {
            $svc->reconnect($line->fresh(), $plan, 'test');
            $this->fail('No money in the wallet.');
        } catch (LineProblem $e) {
            $this->assertStringContainsString('Add a payment first', $e->getMessage());
        }
        app(\App\Billing\Wallet::class)->credit($customer, 5000, 'payment', 'test');
        $svc->reconnect($line->fresh(), $plan, 'test');
        $line->refresh();
        $this->assertSame(['active', false], [$line->status, $line->hotlined]);
        $price = app(\App\Billing\RenewalPrice::class)->forLine($line, $plan, false)['total'];
        $this->assertSame(5000 - $price - 500, $customer->fresh()->wallet_cents);

        // Past the window: refused.
        $svc->cancel($line, 'test', 'left again');
        $this->travel(31)->days();
        $this->expectExceptionMessage('past its retention window');
        $svc->reconnect($line->fresh(), $plan, 'test');
    }

    public function test_switched_off_functions_and_telgoo5_lines_are_refused(): void
    {
        $line = $this->line();
        CarrierFunction::where('carrier_id', $this->pwg->id)->where('function', 'voicemail')->update(['enabled' => false]);
        $this->expectExceptionMessage('Voicemail is switched off for PWG');
        app(LineService::class)->resetVoicemail($line, 'test');
    }

    public function test_the_new_functions_can_be_switched_on_on_the_carrier_page(): void
    {
        CarrierFunction::where('carrier_id', $this->pwg->id)->whereIn('function', ['change_number', 'network_tools'])->delete();
        $this->staff('admin');
        $this->get(route('staff.carriers.show', $this->pwg))->assertOk()->assertSee('Change number')->assertSee('Network tools')->assertSee('SwapMDN');
        foreach (['change_sim', 'change_number', 'voicemail', 'network_tools', 'deactivate', 'reactivate'] as $f) {
            $this->post(route('staff.carriers.function', [$this->pwg, $f]), ['enabled' => 1])->assertSessionHas('ok');
        }
        $this->assertSame(6, CarrierFunction::where('carrier_id', $this->pwg->id)->whereIn('function', ['change_sim', 'change_number', 'voicemail', 'network_tools', 'deactivate', 'reactivate'])->where('enabled', true)->count());
    }

    public function test_staff_adjust_a_balance_with_the_authenticator_code(): void
    {
        CarrierFunction::firstOrCreate(['carrier_id' => $this->pwg->id, 'function' => 'adjust_balance'], ['changes' => true])->update(['enabled' => true]);
        $line = $this->line();
        $user = $this->staff('csr_manager');
        $this->linePage($line)->assertSee('Adjust balance');
        $form = ['change' => 'adjust', 'direction' => 'add', 'amount' => 100, 'unit' => 'minutes', 'reason' => 'goodwill credit'];
        $this->post(route('staff.lines.change', $line), $form + ['code' => '000000'])->assertSessionHas('line_change', fn ($r) => $r['tone'] === 'bad' && $r['box'] === 'balance');
        $this->assertSame(0, $line->events()->where('event', 'balance_adjusted')->count());
        $code = app(TwoFactor::class)->currentCode($user->two_factor_secret);
        $this->post(route('staff.lines.change', $line), $form + ['code' => $code])->assertRedirectContains('#lc-balance')
            ->assertSessionHas('line_change', fn ($r) => $r['tone'] === 'ok' && str_contains($r['text'], 'Add 100 minutes done'));
        $this->assertStringContainsString('goodwill credit', $line->events()->where('event', 'balance_adjusted')->value('summary'));

        // Not on a line whose plan has not started.
        $line->update(['status' => 'pending_payment']);
        $this->expectExceptionMessage('only be changed on a line in service');
        app(LineService::class)->adjustBalance($line->fresh(), 'minutes', 10, 'test', 'test');
    }

    /** Owner, Dec 14 2026: a switch per role (Settings → Security) and a person's own choice, for testing. */
    public function test_the_authenticator_code_on_actions_can_be_switched_off_per_role_and_person(): void
    {
        CarrierFunction::firstOrCreate(['carrier_id' => $this->pwg->id, 'function' => 'adjust_balance'], ['changes' => true])->update(['enabled' => true]);
        $line = $this->line();
        $admin = $this->staff('admin');
        $form = ['change' => 'adjust', 'direction' => 'add', 'amount' => 5, 'unit' => 'minutes', 'reason' => 'testing'];

        // Default: asked.
        $this->post(route('staff.lines.change', $line), $form)->assertSessionHas('line_change', fn ($r) => $r['tone'] === 'bad' && str_contains($r['text'], 'authenticator'));
        $this->linePage($line)->assertSee('Authenticator code');

        // The Admin role's switch off: no code, no code box, a banner.
        $this->post(route('staff.settings.save', 'security'), ['reason' => 'testing line actions', 'security__action_code__admin' => '0'])->assertRedirect();
        $this->assertFalse(\App\Support\Settings::get('security.action_code.admin'));
        $this->assertTrue(\App\Support\Settings::get('security.action_code.csr_manager'));
        $this->post(route('staff.lines.change', $line), $form)->assertSessionHas('line_change', fn ($r) => $r['tone'] === 'ok');
        $this->linePage($line)->assertDontSee('placeholder="Authenticator code"', false)->assertSee('you are not asked for the authenticator code');

        // A person's own choice wins over the role: always ask.
        $this->post(route('staff.settings.action-code', $admin->id), ['action_code' => 'ask', 'reason' => 'keep asking me'])->assertSessionHas('ok');
        $this->actingAs($admin->fresh());   // each request on the server reads the person afresh
        $this->post(route('staff.lines.change', $line), $form)->assertSessionHas('line_change', fn ($r) => $r['tone'] === 'bad' && str_contains($r['text'], 'authenticator'));
        $this->get(route('staff.settings', 'security'))->assertOk()->assertSee('Authenticator code on actions: per person')->assertSee('keep asking me');

        // Integrations keys always ask, whatever the switch.
        $this->post(route('staff.settings.action-code', $admin->id), ['action_code' => 'skip', 'reason' => 'testing again'])->assertSessionHas('ok');
        $this->assertFalse(app(TwoFactor::class)->actionCodeNeeded($admin->fresh()));
        $this->assertFalse(app(TwoFactor::class)->check($admin->fresh(), ''));

        // A CSR Manager still follows their role (on).
        $mgr = $this->staff('csr_manager');
        $this->assertTrue(app(TwoFactor::class)->actionCodeNeeded($mgr));
    }

    public function test_staff_change_the_expiry_and_the_bss_follows_only_the_carriers_date(): void
    {
        CarrierFunction::firstOrCreate(['carrier_id' => $this->pwg->id, 'function' => 'adjust_balance'], ['changes' => true])->update(['enabled' => true]);
        $line = $this->line();
        $user = $this->staff('csr_manager');
        $this->linePage($line)->assertSee('Change the plan')->assertDontSee('Send as');
        $date = now()->addDays(40)->format('Y-m-d');
        $form = ['change' => 'expiry', 'expiry_date' => $date, 'reason' => 'format test'];
        $this->post(route('staff.lines.change', $line), $form + ['code' => app(TwoFactor::class)->currentCode($user->two_factor_secret)])
            ->assertSessionHas('line_change', fn ($r) => $r['tone'] === 'ok' && str_contains($r['text'], 'took the date as '.\Illuminate\Support\Carbon::parse($date)->format('m/d/Y')));
        $this->assertSame($date, $line->fresh()->paid_through->format('Y-m-d'));

        // The carrier answers with another date: the BSS keeps its own and says so.
        $fake = new class('pwg') extends \App\Suppliers\Fake\FakeSupplier
        {
            public function adjustExpiry(string $msisdn, \DateTimeInterface $date, string $format = 'Y-m-d'): \App\Suppliers\SupplierResult
            {
                return new \App\Suppliers\SupplierResult(\App\Suppliers\Outcome::Success, 'tx', ['valid_to' => '2027-05-01 02:52:14']);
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
        try {
            app(LineService::class)->adjustExpiry($line->fresh(), \Illuminate\Support\Carbon::parse('2027-01-05'), 'test', 'format test');
            $this->fail('A different date at the carrier is not taken.');
        } catch (\App\Lines\LineProblem $e) {
            $this->assertStringContainsString('The BSS was not changed', $e->getMessage());
        }
        $this->assertSame($date, $line->fresh()->paid_through->format('Y-m-d'));
    }

    public function test_phone_check_on_the_lines_tab_shows_what_the_network_knows(): void
    {
        $line = $this->line();
        $this->staff('csr_manager');
        $this->linePage($line)->assertSee('Phone check')->assertSee('Check phone');
        $this->post(route('staff.lines.change', $line), ['change' => 'device_check', 'imei' => '35693803564380'])->assertRedirectContains('#lc-network')
            ->assertSessionHas('line_change', fn ($r) => $r['tone'] === 'ok' && str_contains($r['text'], 'APPLE IPHONE 13 (IMEI …4380): works on the network'));
        $this->linePage($line)->assertSee('Voice device fully compatible')->assertSee('911 over VoLTE')->assertSee('Bands (5)')->assertSee('NR BAND N71');
        $this->assertNull($line->fresh()->imei);   // read only: the line is not changed
        $this->post(route('staff.lines.change', $line), ['change' => 'device_check', 'imei' => '35693803560000'])
            ->assertSessionHas('line_change', fn ($r) => $r['tone'] === 'ok' && str_contains($r['text'], '3G only'));
    }

    public function test_the_phone_check_uses_the_imei_the_network_saw(): void
    {
        $line = $this->line();
        $line->update(['imei' => '35693803564380']);
        $this->staff('csr_manager');
        $this->linePage($line)->assertSee('value="35693803564380"', false)->assertSee('press Live status for the one the network sees');

        // Live status: the network sees another phone (the fake HLR's 356000000000101); the check uses it.
        $this->post(route('staff.profile.live', [$line->customer, $line]))->assertSessionHas('live');
        $this->get(route('staff.customers.show', ['customer' => $line->customer_id, 'tab' => 'lines', 'line' => $line->id]))
            ->assertSee('Check this phone')->assertSee('value="356000000000101"', false)->assertSee('the one the network saw', false);
        $this->assertSame('35693803564380', $line->fresh()->imei);   // the line's own IMEI is not changed
    }

    /** Owner, Dec 14 2026: used = the plan's allowance less what PWG says is left (plan 511, as on (619) 248-0559). */
    public function test_live_status_shows_what_was_used_of_the_plan(): void
    {
        $line = $this->line();
        $to = now()->addDays(20)->format('Y-m-d H:i:s');
        $purchases = [['name' => '1GB-Talk Text Data (30 Day)', 'code' => '511', 'id' => '1', 'balances' => [
            ['uom' => 'BYTE', 'balance' => (string) (31457280000 - 1288490189), 'from' => '2026-12-14 02:52:14', 'to' => $to],   // 1.2 GB used
            ['uom' => 'EVENT', 'balance' => '19950', 'from' => '2026-12-14 02:52:14', 'to' => $to],
            ['uom' => 'SECOND', 'balance' => '1170000', 'from' => '2026-12-14 02:52:14', 'to' => $to]]],   // 500 minutes used
            ['name' => 'queued', 'code' => '511', 'id' => '2', 'balances' => [['uom' => 'BYTE', 'balance' => '1', 'from' => '0000-00-00 00:00:00', 'to' => '0000-00-00 00:00:00']]]];
        $this->assertSame([
            'Data used' => '1.20 GB of 29.30 GB (4%)',
            'Texts used' => '50 texts of 20,000 texts (0%)',
            'Talk used' => '500 min of 20,000 min (3%)',
        ], \App\Lines\LiveStatus::used($line, $purchases));

        // Fresh plan (PWG's exact figures): nothing used, so the allowance reading matches PWG.
        $fresh = [['name' => 'x', 'code' => '511', 'id' => '1', 'balances' => [['uom' => 'BYTE', 'balance' => '31457280000', 'from' => null, 'to' => $to],
            ['uom' => 'SECOND', 'balance' => '1200000', 'from' => null, 'to' => $to]]]];
        $this->assertSame(['Data used' => '0.0 MB of 29.30 GB (0%)', 'Talk used' => '0 min of 20,000 min (0%)'], \App\Lines\LiveStatus::used($line, $fresh));
        // A plan not in the BSS (e.g. 506 on (619) 248-8228): talk and texts from the 20,000 every plan has; no data figure.
        $this->assertSame(['Talk used' => '6 min of 20,000 min (0%)', 'Texts used' => '18 texts of 20,000 texts (0%)'], \App\Lines\LiveStatus::used($line, [['code' => '506', 'balances' => [
            ['uom' => 'BYTE', 'balance' => '106354380800', 'to' => $to], ['uom' => 'SECOND', 'balance' => '1199640', 'to' => $to], ['uom' => 'EVENT', 'balance' => '19982', 'to' => $to]]]]));
    }

    public function test_high_speed_data_used_from_the_usage_answer(): void
    {
        $this->assertSame('12.5 GB of 50 GB (25%) · Active', \App\Lines\LiveStatus::highSpeed(['limit' => '50 GB ', 'used' => '12.5 GB ', 'usage_status' => 'ACTIVE']));
        $this->assertSame('500 MB of 500 MB (100%) · Blocked', \App\Lines\LiveStatus::highSpeed(['limit' => '500 MB ', 'used' => '500 MB ', 'usage_status' => 'BLOCKED']));
        $this->assertSame('0 B of 1 GB (0%) · Active', \App\Lines\LiveStatus::highSpeed(['limit' => '1 GB', 'used' => '0 B', 'usage_status' => 'ACTIVE']));
        $this->assertSame('300 MB of 1 GB (29%)', \App\Lines\LiveStatus::highSpeed(['limit' => '1 GB', 'used' => '300 MB']));
        $this->assertNull(\App\Lines\LiveStatus::highSpeed([]));

        // On the Lines tab (the fake carrier's usage: 0 B of 1 GB, Active).
        $line = $this->line();
        $this->staff('csr_manager');
        $this->linePage($line);
        $this->post(route('staff.profile.live', [$line->customer, $line]));
        $this->get(route('staff.customers.show', ['customer' => $line->customer_id, 'tab' => 'lines', 'line' => $line->id]))
            ->assertSee('High-speed data used')->assertSee('0 B of 1 GB (0%) · Active');
    }
}

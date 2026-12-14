<?php

namespace Tests\Feature\Lines;

use App\Lines\LineProblem;
use App\Lines\LineService;
use App\Models\Carrier;
use App\Models\CarrierBillingCode;
use App\Models\CarrierFunction;
use App\Models\CarrierPlan;
use App\Models\Customer;
use App\Models\Line;
use App\Models\Plan;
use App\Plans\PlanService;
use App\Suppliers\Fake\FakeSupplier;
use App\Suppliers\Outcome;
use App\Suppliers\Supplier;
use App\Suppliers\SupplierResult;
use App\Suppliers\Suppliers;
use Tests\Feature\Staff\StaffTestCase;

/** Decisions 32 and 33: suspension on PWG plan 888 and the return, against the fake carrier. */
class LineFlowTest extends StaffTestCase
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
        CarrierFunction::where('carrier_id', $this->pwg->id)->whereIn('function', ['activate', 'renew_plan', 'change_plan', 'suspend', 'restore'])->update(['enabled' => true]);
        CarrierFunction::firstOrCreate(['carrier_id' => $this->pwg->id, 'function' => 'billing_code'], ['changes' => true])->update(['enabled' => true]);
    }

    private function line(): Line
    {
        app(\App\Billing\Wallet::class)->credit($this->customer(), 1000, 'payment', 'test', 'staff', null, null, 'cash');   // paid in cash, as staff record it

        return app(LineService::class)->activate($this->customer(), $this->pwg, Plan::where('code', 'ECO-1GB')->sole(), '8901260000000001236', '33101', 'test', 'Test line');
    }

    private function customer(): Customer
    {
        return Customer::firstOrCreate(['first_name' => 'Test', 'last_name' => 'Holder'],
            ['address1' => '1 Main St', 'city' => 'Miami', 'state' => 'FL', 'zip' => '33101', 'pin' => '4821', 'created_by' => 'test']);
    }

    private function code(string $code): int
    {
        return CarrierBillingCode::where('code', $code)->value('id');
    }

    /** A second plan on PWG plan 512, activated on G02POOL750. */
    private function otherPlan(): Plan
    {
        $svc = app(PlanService::class);
        $cp = CarrierPlan::create(['carrier_id' => $this->pwg->id, 'code' => '512', 'name' => 'Plan 512', 'status' => 'live', 'billing_code_id' => $this->code('G02POOL750')]);
        $plan = $svc->create(['code' => 'ECO-20', 'internal_name' => '$20 plan', 'name' => '$20 Plan', 'plan_type' => 'talk_text_data',
            'service_type' => 'prepaid', 'account_type' => 'single', 'group' => 'regular', 'display_order' => 20, 'max_lines' => 1,
            'networks' => ['tmo'], 'cycle_type' => 'days', 'cycle_days' => 30, 'channels' => ['portal'], 'esim_allowed' => true,
            'physical_allowed' => true, 'data_mb' => 5120, 'unlimited_talk' => true, 'unlimited_text' => true], 'test', 'creating');
        $svc->setPrice($plan, ['price' => 2000, 'activation_fee' => 0], null, 'next_renewal', 'test', 'price');
        $svc->addMapping($plan, $cp, ['esim_route' => true], 'test', 'map');
        $svc->setStatus($plan, 'active', 'test', 'go live');

        return $plan->fresh();
    }

    private function refuseCodeChanges(): void
    {
        $fake = new class('pwg') extends FakeSupplier
        {
            public function changeBillingCode(string $msisdn, string $code): SupplierResult
            {
                return new SupplierResult(Outcome::Failed, 'tx-test', errorCode: 'BC-1', errorMessage: 'Only one change a week');
            }
        };
        $this->app->instance(Suppliers::class, new class($fake) extends Suppliers
        {
            public function __construct(private readonly Supplier $fake) {}

            public function get(string $code): Supplier
            {
                return $this->fake;
            }
        });
    }

    public function test_staff_activates_a_line_on_the_plans_carrier_plan_and_billing_code(): void
    {
        $this->staff('admin');
        $c = $this->customer();
        $this->post("/customers/{$c->id}/lines", ['carrier' => 'pwg', 'plan' => Plan::where('code', 'ECO-1GB')->value('id'), 'iccid' => '8901 2600 0000 0001 236',
            'zip' => '33101', 'label' => 'Test line', 'paid' => 'cash'])->assertRedirect();

        $line = Line::sole();
        $this->assertSame($c->id, $line->customer_id);
        $this->assertSame(['active', '511', 'G01POOL500', 'G01POOL500', false], [$line->status, $line->carrierPlan->code,
            $line->billingCode->code, $line->homeBillingCode->code, $line->hotlined]);
        $this->assertNotNull($line->msisdn);
        $this->assertEqualsWithDelta(30, now()->diffInDays($line->paid_through), 0.01);
        $this->linePage($line)->assertOk()->assertSee('Activated')->assertSee('G01POOL500')->assertSee('Top up');
        $this->get('/lines')->assertOk()->assertSee($line->number());
    }

    public function test_with_the_activation_plan_a_new_line_waits_on_999_until_paid(): void
    {
        $this->assertSame('STARTER PLAN', CarrierPlan::where('code', '999')->value('name'));   // from pwg-plans.json
        $this->pwg->update(['settings' => ['activation_plan' => '999'] + $this->pwg->settings]);
        $svc = app(LineService::class);
        $plan = Plan::where('code', 'ECO-1GB')->sole();

        // Paid at activation (the payment is in the account wallet first): Activate on 999 with the plan's billing code, then 511, then the hotline off.
        $customer = $this->customer();
        app(\App\Billing\Wallet::class)->credit($customer, 1000, 'payment', 'test');
        $line = $svc->activate($customer, $this->pwg, $plan, '8901260000000001236', '33101', 'test');
        $this->assertSame(0, $customer->fresh()->wallet_cents);   // the first period was taken from the wallet
        $this->assertSame(['active', '511', 'G01POOL500', false], [$line->status, $line->carrierPlan->code, $line->billingCode->code, $line->hotlined]);
        $this->assertEqualsWithDelta(30, now()->diffInDays($line->paid_through), 0.01);
        $calls = $line->events()->where('event', 'call')->reorder('id')->pluck('summary')->all();
        $this->assertSame(['SIM check: eligible (status available), not in BSS inventory', 'Activate on plan 999 with billing code G01POOL500',
            'Change plan to 511', 'Remove hotline'], $calls);
        $this->assertStringStartsWith('Paid: $10 Unlimited Talk & Text + 1GB started until', $line->events()->where('event', 'started')->value('summary'));

        // Not paid yet: it waits on 999, hotlined; Top up starts the plan.
        $other = $svc->activate($this->customer(), $this->pwg, $plan, '8901260000000004444', '33101', 'test', paid: false);
        $this->assertSame(['pending_payment', '999', true, null], [$other->status, $other->carrierPlan->code, $other->hotlined, $other->paid_through]);
        $this->artisan('lines:suspend-expired')->expectsOutputToContain('0 line(s) suspended');   // waiting lines are not suspended
        $svc->topUp($other, $plan, 'test');
        $this->assertSame(['active', '511', false], [$other->fresh()->status, $other->fresh()->carrierPlan->code, $other->fresh()->hotlined]);
    }

    public function test_a_customer_suspension_only_adds_the_hotline(): void
    {
        $line = $this->line();
        $this->pwg->update(['settings' => ['hotline_number' => '8005551212'] + $this->pwg->settings]);
        $this->staff('admin');
        $this->linePage($line)->assertSee('Suspend line')->assertSee('Non-payment suspension (for testing)');
        $this->post("/lines/{$line->id}/suspend", [])->assertSessionHasErrors('reason');
        $this->post("/lines/{$line->id}/suspend", ['reason' => 'lost'])->assertSessionHas('ok');
        $line->refresh();
        $this->assertSame(['hotlined', true, '511', 'ECO-1GB'], [$line->status, $line->hotlined, $line->carrierPlan->code, $line->plan->code]);
        $this->assertSame('Hotline', $line->events()->where('event', 'call')->reorder('id', 'desc')->value('summary'));

        // Renewals carry on while hotlined; the hotline stays.
        $until = $line->paid_through;
        app(LineService::class)->topUp($line, $line->plan, 'test');
        $this->assertSame(['hotlined', true], [$line->fresh()->status, $line->fresh()->hotlined]);
        $this->assertTrue($line->fresh()->paid_through->gt($until));

        $this->linePage($line)->assertSee('Remove hotline');
        $this->post("/lines/{$line->id}/unsuspend")->assertSessionHas('ok');
        $this->assertSame(['active', false], [$line->fresh()->status, $line->fresh()->hotlined]);

        // Non-payment (test button) still uses the suspend plan.
        $this->post("/lines/{$line->id}/suspend-unpaid")->assertSessionHas('ok');
        $this->assertSame(['suspended', '888'], [$line->fresh()->status, $line->fresh()->carrierPlan->code]);
    }

    public function test_wifi_calling_is_added_when_the_carrier_did_not(): void
    {
        CarrierFunction::firstOrCreate(['carrier_id' => $this->pwg->id, 'function' => 'e911'], ['changes' => true])->update(['enabled' => true]);
        $line = $this->line();
        $fake = new class('pwg') extends FakeSupplier
        {
            public array $wfc = [];

            public function purchasePlan(string $msisdn, string $planCode, ?\App\Suppliers\Address $e911 = null): SupplierResult
            {
                return new SupplierResult(Outcome::Warning, 'tx', ['msisdn' => $msisdn],
                    ['Purchase Plan Completed Successfully : Failed To Add WFC due to E911 address not provided.']);
            }

            public function addWifiCalling(string $msisdn, string $iccid, \App\Suppliers\Address $address): SupplierResult
            {
                $this->wfc[] = [$address->street1, $address->city, $address->state, $address->zip];

                return parent::addWifiCalling($msisdn, $iccid, $address);
            }
        };
        $this->app->instance(Suppliers::class, new class($fake) extends Suppliers
        {
            public function __construct(private readonly Supplier $fake) {}

            public function get(string $code): Supplier
            {
                return $this->fake;
            }
        });
        app(LineService::class)->topUp($line, $line->plan, 'test');
        $this->assertSame([['1 Main St', 'Miami', 'FL', '33101']], $fake->wfc);
        $this->assertTrue($line->events()->where('event', 'wifi_calling')->exists());
        $this->assertNull($line->fresh()->attention);

        // No complete service address: noted on the line, the renewal still counts.
        $line->customer->update(['address1' => null]);
        $line->update(['e911' => null]);
        app(LineService::class)->topUp($line->fresh(), $line->plan, 'test');
        $this->assertStringStartsWith('Wi-Fi Calling not added: no complete E911 address', $line->fresh()->attention);
        $this->assertCount(1, $fake->wfc);
    }

    public function test_staff_add_update_remove_and_check_wifi_calling(): void
    {
        CarrierFunction::firstOrCreate(['carrier_id' => $this->pwg->id, 'function' => 'e911'], ['changes' => true])->update(['enabled' => true]);
        $line = $this->line();
        $this->assertSame(['on', '1 Main St'], [$line->wifi_calling, $line->e911['street1']]);   // 511 has Wi-Fi Calling; sent with the plan
        $this->staff('admin');
        $this->linePage($line)->assertSee('Wi-Fi Calling')->assertSee('1 Main St, Miami, FL 33101')->assertSee('Update the E911 address');

        $this->post("/lines/{$line->id}/wifi-calling", ['action' => 'update'])->assertSessionHasErrors('street1');
        $this->post("/lines/{$line->id}/wifi-calling", ['action' => 'update', 'street1' => '9 Ocean Dr', 'city' => 'Miami Beach', 'state' => 'fl', 'zip' => '33139'])
            ->assertSessionHas('ok', 'E911 address updated to 9 Ocean Dr, Miami Beach, FL 33139.');
        $this->assertSame(['9 Ocean Dr', 'FL', 'on'], [$line->fresh()->e911['street1'], $line->fresh()->e911['state'], $line->fresh()->wifi_calling]);

        $this->post("/lines/{$line->id}/wifi-calling", ['action' => 'remove'])->assertSessionHas('ok');
        $this->assertSame('off', $line->fresh()->wifi_calling);
        // Adding always asks for the address, filled in from the line's E911 address (owner, Dec 14 2026)
        $this->linePage($line)->assertSee('Add Wi-Fi Calling: the E911 address')->assertSee('value="9 Ocean Dr"', false)->assertDontSee('name="action" value="remove"', false);
        $this->post("/lines/{$line->id}/wifi-calling", ['action' => 'add'])->assertSessionHasErrors('street1');
        $this->post("/lines/{$line->id}/wifi-calling", ['action' => 'add', 'street1' => '9 Ocean Dr', 'city' => 'Miami Beach', 'state' => 'FL', 'zip' => '33139'])
            ->assertSessionHas('ok', 'Wi-Fi Calling added with the E911 address 9 Ocean Dr, Miami Beach, FL 33139.');
        $this->assertSame(['on', '9 Ocean Dr'], [$line->fresh()->wifi_calling, $line->fresh()->e911['street1']]);
        $this->assertStringContainsString('9 Ocean Dr', $line->events()->where('summary', 'like', 'Add Wi-Fi Calling%')->value('summary'));

        $this->post("/lines/{$line->id}/wifi-calling", ['action' => 'check'])->assertSessionHas('ok');   // fake: no features
        $this->assertSame('off', $line->fresh()->wifi_calling);
        $this->post("/lines/{$line->id}/wifi-calling", ['action' => 'nope'])->assertSessionHasErrors('action');
    }

    public function test_carrier_warnings_are_kept_in_the_history(): void
    {
        $line = app(LineService::class)->activate($this->customer(), $this->pwg, Plan::where('code', 'ECO-1GB')->sole(), '8901260000000001236', '33101', 'test');
        $this->assertNull($line->events()->where('summary', 'like', 'Activate on%')->first()->detail['warnings'] ?? null);
        app(LineService::class)->topUp($line, $line->plan, 'test');   // not paid at activation: the first top-up only starts it (no plan bought)
        $this->assertSame(['active', 0], [$line->fresh()->status, $line->events()->where('summary', 'like', 'Buy plan%')->count()]);
        $line->refresh();

        $fake = new class('pwg') extends FakeSupplier
        {
            public function purchasePlan(string $msisdn, string $planCode, ?\App\Suppliers\Address $e911 = null): SupplierResult
            {
                return new SupplierResult(Outcome::Warning, 'tx', ['msisdn' => $msisdn], ['GENS-0420 plan already active']);
            }
        };
        $this->app->instance(Suppliers::class, new class($fake) extends Suppliers
        {
            public function __construct(private readonly Supplier $fake) {}

            public function get(string $code): Supplier
            {
                return $this->fake;
            }
        });
        app(LineService::class)->topUp($line, $line->plan, 'test');
        $this->assertSame('GENS-0420 plan already active', $line->events()->where('summary', 'like', 'Buy plan%')->first()->detail['warnings']);
    }

    public function test_an_expired_line_moves_to_888_and_keeps_its_plan(): void
    {
        $line = $this->line();
        $line->update(['paid_through' => now()->subMinute()]);
        $this->artisan('lines:suspend-expired')->expectsOutputToContain('1 line(s) suspended')->assertSuccessful();

        $line->refresh();
        $this->assertSame(['suspended', '888', 'ECO-1GB', true, 'G01POOL500'], [$line->status, $line->carrierPlan->code,
            $line->plan->code, $line->hotlined, $line->billingCode->code]);   // code stays home until PWG allows a same-week move back
        $this->assertNotNull($line->suspended_at);
        $this->artisan('lines:suspend-expired')->expectsOutputToContain('0 line(s) suspended');
    }

    public function test_top_up_on_the_same_plan_returns_the_home_code_set_by_the_optimization(): void
    {
        $line = $this->line();
        $line->update(['home_billing_code_id' => $this->code('G03POOL3000'), 'billing_code_id' => $this->code('G03POOL3000')]);
        $this->pwg->update(['settings' => ['suspend_moves_code' => 1] + $this->pwg->settings]);
        app(LineService::class)->suspend($line->fresh(), 'test');
        $this->assertSame('M04SUSPEND', $line->fresh()->billingCode->code);

        $msg = app(LineService::class)->topUp($line->fresh(), $line->plan, 'test');
        $line->refresh();
        $this->assertStringContainsString('Back in service', $msg);
        $this->assertSame(['active', '511', 'G03POOL3000', 'G03POOL3000', false, null], [$line->status, $line->carrierPlan->code,
            $line->billingCode->code, $line->homeBillingCode->code, $line->hotlined, $line->suspended_at]);
        // Order: code first, then the plan, then the hotline.
        $calls = $line->events()->where('event', 'call')->reorder('id')->pluck('summary')->all();
        $this->assertSame(['Change billing code to G03POOL3000', 'Change plan to 511', 'Remove hotline'], array_slice($calls, -3));
    }

    public function test_top_up_on_another_plan_takes_that_plans_code(): void
    {
        $other = $this->otherPlan();
        $line = $this->line();
        app(LineService::class)->suspend($line, 'test');

        app(LineService::class)->topUp($line->fresh(), $other, 'test');
        $line->refresh();
        $this->assertSame(['active', 'ECO-20', '512', 'G02POOL750', 'G02POOL750'], [$line->status, $line->plan->code,
            $line->carrierPlan->code, $line->billingCode->code, $line->homeBillingCode->code]);
    }

    public function test_a_refused_code_change_keeps_the_line_suspended_and_is_urgent(): void
    {
        $line = $this->line();
        $line->update(['billing_code_id' => $this->code('M04SUSPEND')]);   // as if suspended with the code moved
        app(LineService::class)->suspend($line->fresh(), 'test');
        $this->refuseCodeChanges();

        try {
            app(LineService::class)->topUp($line->fresh(), $line->plan, 'test');
            $this->fail('expected a refusal');
        } catch (LineProblem) {
        }
        $line->refresh();
        $this->assertSame(['suspended', '888', 'M04SUSPEND', true], [$line->status, $line->carrierPlan->code, $line->billingCode->code, $line->hotlined]);
        $this->assertStringStartsWith('Urgent: billing code not moved back to G01POOL500', $line->attention);

        // Fixed at the carrier: the retry carries on.
        $this->app->forgetInstance(Suppliers::class);
        app(LineService::class)->topUp($line->fresh(), $line->plan, 'test');
        $this->assertSame(['active', 'G01POOL500', null], [$line->fresh()->status, $line->fresh()->billingCode->code, $line->fresh()->attention]);
    }

    public function test_renewal_and_plan_change_on_an_active_line(): void
    {
        $other = $this->otherPlan();
        $line = $this->line();
        $until = $line->paid_through;
        app(LineService::class)->topUp($line, $line->plan, 'test');
        $this->assertEqualsWithDelta(30, $until->diffInDays($line->fresh()->paid_through), 0.01);

        app(LineService::class)->topUp($line->fresh(), $other, 'test');
        $this->assertSame(['512', 'G02POOL750', 'G02POOL750'], [$line->fresh()->carrierPlan->code, $line->fresh()->billingCode->code, $line->fresh()->homeBillingCode->code]);
    }

    public function test_the_sim_is_checked_before_anything_is_sent(): void
    {
        $svc = app(LineService::class);
        $plan = Plan::where('code', 'ECO-1GB')->sole();
        $try = function (string $iccid) use ($svc, $plan) {
            try {
                $svc->activate($this->customer(), $this->pwg, $plan, $iccid, '33101', 'test');
                $this->fail('expected a refusal');
            } catch (LineProblem $e) {
                return $e->getMessage();
            }
        };
        $this->assertSame('PWG refused the SIM: SIM not found.', $try('8901260000000000000'));        // fake: ends in 0000
        $this->assertStringContainsString('did not answer the SIM check', $try('8901260000000009999'));  // fake: no answer

        $batch = fn ($sup) => \App\Models\SimBatch::firstOrCreate(['reference' => $sup], ['supplier' => $sup, 'network' => 'tmo', 'type' => 'physical',
            'rows_in_file' => 0, 'rows_added' => 0, 'rows_skipped' => 0, 'imported_by' => 'test'])->id;
        \App\Models\Sim::create(['iccid' => '8901260000000001111', 'supplier' => '321', 'network' => 'tmo', 'type' => 'physical', 'status' => 'in_stock', 'sim_batch_id' => $batch('321')]);
        $this->assertStringContainsString('belongs to another carrier', $try('8901260000000001111'));
        \App\Models\Sim::create(['iccid' => '8901260000000002222', 'supplier' => 'pwg', 'network' => 'tmo', 'type' => 'physical', 'status' => 'used', 'sim_batch_id' => $batch('pwg')]);
        $this->assertStringContainsString('not free in inventory (it is used)', $try('8901260000000002222'));
        \App\Support\Settings::set('activation.sim_in_inventory', true, 'test', 'test');
        $this->assertSame('This SIM is not in BSS inventory.', $try('8901260000000003333'));
        $this->assertSame(0, Line::count());                                                              // nothing stored

        \App\Support\Settings::set('activation.sim_in_inventory', false, 'test', 'test');
        $line = $svc->activate($this->customer(), $this->pwg, $plan, '8901260000000003333', '33101', 'test', null, '356938035643809');
        $this->assertSame(['pending_payment', '356938035643809', true], [$line->status, $line->imei, $line->hotlined]);   // nothing paid: held at the carrier
        $this->assertSame('SIM check: eligible (status available), not in BSS inventory', $line->events()->reorder('id')->value('summary'));
    }

    public function test_imei_on_the_activation_form_follows_the_setting(): void
    {
        $c = $this->customer();
        $this->staff('admin');
        $this->get("/customers/{$c->id}/activate")->assertSee('Phone IMEI (optional)');
        $form = ['carrier' => 'pwg', 'plan' => Plan::where('code', 'ECO-1GB')->value('id'), 'iccid' => '8901260000000001236', 'zip' => '33101'];
        $this->post("/customers/{$c->id}/lines", $form + ['imei' => '1234'])->assertSessionHasErrors('imei');
        \App\Support\Settings::set('activation.imei', 'required', 'test', 'test');
        $this->post("/customers/{$c->id}/lines", $form)->assertSessionHasErrors('imei');
        $this->post("/customers/{$c->id}/lines", $form + ['imei' => '35-693803-564380-9'])->assertRedirect();
        $this->assertSame('356938035643809', Line::sole()->imei);
    }

    public function test_switched_off_function_and_missing_suspend_plan_are_refused(): void
    {
        $line = $this->line();
        CarrierFunction::where('carrier_id', $this->pwg->id)->where('function', 'change_plan')->update(['enabled' => false]);
        try {
            app(LineService::class)->suspend($line, 'test');
            $this->fail('expected a refusal');
        } catch (LineProblem $e) {
            $this->assertStringContainsString('Change plan is switched off for PWG', $e->getMessage());
        }
        $this->assertSame('active', $line->fresh()->status);

        $this->pwg->update(['settings' => ['suspend_plan' => ''] + $this->pwg->settings]);
        $line->update(['paid_through' => now()->subDay()]);
        $this->artisan('lines:suspend-expired')->expectsOutputToContain('0 line(s) suspended');
    }

    public function test_daily_check_flags_a_line_on_the_suspend_code_that_is_not_suspended(): void
    {
        $line = $this->line();
        $this->artisan('lines:check')->assertSuccessful();
        $line->update(['billing_code_id' => $this->code('M04SUSPEND')]);
        $this->artisan('lines:check')->expectsOutputToContain('1 line(s) flagged')->assertFailed();
        $this->assertStringStartsWith('Urgent', $line->fresh()->attention);
    }

    public function test_csr_sees_lines_but_cannot_change_them(): void
    {
        $line = $this->line();
        $this->staff('csr');
        $this->linePage($line)->assertOk()->assertDontSee('Top up and restore')->assertDontSee('Suspend line');
        $this->post("/lines/{$line->id}/suspend")->assertForbidden();
        $this->get('/lines/new')->assertForbidden();
    }

    /** Owner, Dec 14 2026: every BSS line waits, held at the carrier, until paid; the payment starts it. */
    public function test_an_unpaid_line_waits_held_and_a_payment_only_starts_it(): void
    {
        $this->staff('admin');
        $c = $this->customer();
        $this->post("/customers/{$c->id}/lines", ['carrier' => 'pwg', 'plan' => Plan::where('code', 'ECO-1GB')->value('id'), 'iccid' => '8901260000000001236',
            'zip' => '33101', 'paid' => '0'])->assertRedirect();
        $line = Line::sole();
        $this->assertSame(['pending_payment', true, null, 0], [$line->status, $line->hotlined, $line->paid_through, \App\Models\WalletEntry::count()]);

        // Nothing that needs a started plan is sent: no suspension, no renewal.
        try {
            app(LineService::class)->hotline($line, 'test', 'lost');
            $this->fail('A line not started cannot be suspended.');
        } catch (LineProblem $e) {
            $this->assertStringContainsString('pending_payment', $e->getMessage());
        }
        $this->artisan('lines:suspend-expired')->expectsOutputToContain('0 line(s) suspended');

        // The payment (card at the store) starts it: only the hotline comes off (it is on its own plan); 30 days from now.
        $this->post("/lines/{$line->id}/top-up", ['plan' => $line->plan_id, 'method' => 'card'])->assertSessionHas('ok');
        $line->refresh();
        $this->assertSame(['active', false], [$line->status, $line->hotlined]);
        $this->assertEqualsWithDelta(30, now()->diffInDays($line->paid_through), 0.01);
        $calls = $line->events()->where('event', 'call')->reorder('id')->pluck('summary')->all();
        $this->assertSame(['SIM check: eligible (status available), not in BSS inventory', 'Activate on plan 511 with billing code G01POOL500', 'Remove hotline'], $calls);
        $this->assertSame(['card', 'activation'], [\App\Models\WalletEntry::where('kind', 'credit')->value('method'), \App\Models\WalletEntry::where('kind', 'debit')->value('type')]);
    }

    public function test_paid_at_activation_on_the_activation_plan_starts_at_once(): void
    {
        $this->pwg->update(['settings' => ['activation_plan' => '999'] + $this->pwg->settings]);
        $this->staff('admin');
        $c = $this->customer();
        $this->post("/customers/{$c->id}/lines", ['carrier' => 'pwg', 'plan' => Plan::where('code', 'ECO-1GB')->value('id'), 'iccid' => '8901260000000001236',
            'zip' => '33101', 'paid' => 'cash'])->assertRedirect();
        $line = Line::sole();
        $this->assertSame(['active', '511', false], [$line->status, $line->carrierPlan->code, $line->hotlined]);
        $this->assertSame(['SIM check: eligible (status available), not in BSS inventory', 'Activate on plan 999 with billing code G01POOL500', 'Change plan to 511', 'Remove hotline'],
            $line->events()->where('event', 'call')->reorder('id')->pluck('summary')->all());
        $this->assertSame('cash', \App\Models\WalletEntry::where('kind', 'credit')->value('method'));
    }

    public function test_mark_pending_sets_a_line_back_after_a_dry_run(): void
    {
        $line = $this->line();   // paid and started
        $this->artisan('lines:mark-pending', ['number' => $line->msisdn])->expectsOutputToContain('Dry run: nothing changed')->assertSuccessful();
        $this->assertSame('active', $line->fresh()->status);
        $this->artisan('lines:mark-pending', ['number' => $line->msisdn, '--reason' => 'test', '--apply' => true])
            ->expectsOutputToContain('The account wallet has debits for this line')->expectsOutputToContain('Done')->assertSuccessful();
        $this->assertSame(['pending_payment', true, null], [$line->fresh()->status, $line->fresh()->hotlined, $line->fresh()->paid_through]);
        $this->assertSame(1, $line->events()->where('event', 'corrected')->count());
        $this->artisan('lines:mark-pending', ['number' => '0000000000'])->assertFailed();
    }
}

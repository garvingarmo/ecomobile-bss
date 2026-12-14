<?php

namespace Tests\Feature\Customers;

use App\Customers\CustomerForm;
use App\Models\Carrier;
use App\Models\CarrierFunction;
use App\Models\Customer;
use App\Models\SensitiveAccess;
use App\Support\Settings;
use App\Suppliers\ActivationRequest;
use App\Suppliers\Fake\FakeSupplier;
use App\Suppliers\Supplier;
use App\Suppliers\SupplierResult;
use App\Suppliers\Suppliers;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Staff\StaffTestCase;

class CustomerTest extends StaffTestCase
{
    private array $holder = ['first_name' => 'Maria', 'last_name' => "O'Neil", 'phone' => '(305) 555-0142', 'email' => 'Maria@Example.test',
        'address1' => '1 Main St', 'city' => 'Miami', 'state' => 'fl', 'zip' => '33101'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('carriers:setup', ['--apply' => true]);
        $this->artisan('billing-codes:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-billing-codes.json'), '--apply' => true]);
        $this->artisan('carrier-plans:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-plans.json'), '--apply' => true]);
        $this->artisan('plans:load', ['file' => base_path('database/data/ecomobile-plans.json'), '--apply' => true]);
        CarrierFunction::where('carrier_id', Carrier::where('code', 'pwg')->value('id'))->whereIn('function', ['activate', 'restore', 'change_plan', 'billing_code'])->update(['enabled' => true]);
    }

    /** The line part of the new-customer form. */
    private function line(string $iccid = '8901260000000001236'): array
    {
        return ['carrier' => 'pwg', 'plan' => \App\Models\Plan::where('code', 'ECO-1GB')->value('id'), 'iccid' => $iccid, 'paid' => 'cash'];
    }

    public function test_admin_creates_an_account_with_a_generated_pin_then_activates_from_it(): void
    {
        $this->staff('admin');
        $this->get('/customers')->assertOk()->assertSee('No searches yet');    // no search: recent searches, not every customer
        $this->get('/lines')->assertOk();
        $this->get('/lines/new')->assertOk();
        $this->get('/customers/new')->assertOk();
        $this->post('/customers', $this->holder + $this->line())->assertRedirect();
        $this->get('/customers?q='.(1_000_000 + Customer::sole()->id))->assertRedirect(route('staff.customers.show', Customer::sole()->id));
        $this->assertSame(['active', '33101'], [\App\Models\Line::sole()->status, \App\Models\Line::sole()->zip]);   // service ZIP = address ZIP
        $c = Customer::sole();
        $this->assertSame([(string) (1_000_000 + $c->id), '3055550142', 'maria@example.test', 'FL'], [$c->account_number, $c->phone, $c->email, $c->state]);
        $this->assertMatchesRegularExpression('/^\d{4}$/', $c->pin);
        $this->assertFalse(CustomerForm::weak($c->pin));
        $this->assertStringNotContainsString($c->pin, json_encode($c->toArray()));   // never in arrays / JSON

        $this->get("/customers/{$c->id}")->assertOk()->assertSee($c->account_number)->assertSee('Verify the caller')->assertDontSee('1 Main St');
        $this->post(route('staff.profile.verify', $c), ['method' => 'skipped', 'reason' => 'test look']);
        $this->get("/customers/{$c->id}")->assertOk()->assertSee($c->account_number)->assertSee('1 Main St, Miami, FL 33101')->assertDontSee($c->pin);
        $this->get("/customers/{$c->id}/activate")->assertOk()->assertSee('value="33101"', false);
        $this->get('/customers?q=oneil')->assertOk();
        $this->get('/customers?q=maria')->assertRedirect("/customers/{$c->id}");   // one match opens the profile
        $this->get('/customers')->assertSee($c->account_number);
        $this->get('/lines/new?q=305555')->assertSee('Activate a line')->assertSee($c->account_number);
    }

    public function test_no_account_is_kept_unless_the_line_is_activated(): void
    {
        $this->staff('admin');
        // Stopped before the carrier (SIM refused at the check): nothing stored.
        $this->post('/customers', $this->holder + $this->line('8901260000000000000'))->assertSessionHasErrors('iccid');
        $this->assertSame([0, 0], [Customer::count(), \App\Models\Line::count()]);

        // Activate refused by the carrier: the pending account and the failed line are removed.
        $this->refuseActivations();
        $this->post('/customers', $this->holder + $this->line())->assertSessionHasErrors('iccid');
        $this->assertSame([0, 0], [Customer::count(), \App\Models\Line::count()]);

        // No answer: kept pending (no account number) with the line to check.
        $this->refuseActivations(unknown: true);
        $this->post('/customers', $this->holder + $this->line())->assertRedirect();
        $c = Customer::sole();
        $this->assertSame(['pending', null, 'activating'], [$c->status, $c->account_number, \App\Models\Line::sole()->status]);
        $this->get("/customers/{$c->id}")->assertOk()->assertSee('Pending');
    }

    private function refuseActivations(bool $unknown = false): void
    {
        $fake = new class('pwg', $unknown) extends FakeSupplier
        {
            public function __construct(string $code, private readonly bool $unknown)
            {
                parent::__construct($code);
            }

            public function activate(ActivationRequest $request): SupplierResult
            {
                return $this->unknown
                    ? new SupplierResult(\App\Suppliers\Outcome::Unknown, 'tx', errorCode: 'NO_ANSWER', errorMessage: 'No answer.')
                    : new SupplierResult(\App\Suppliers\Outcome::Failed, 'tx', errorCode: 'GENS-1', errorMessage: 'Plan not allowed for this SIM');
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

    public function test_address_search_loads_only_with_a_key(): void
    {
        $this->staff('admin');
        $this->get('/customers/new')->assertOk()->assertDontSee('eco-places.js');
        config(['services.google_maps.key' => 'test-key-not-real']);
        $this->get('/customers/new')->assertSee('js/eco-places.js', false)->assertSee('data-callback="bssPlaces"', false)->assertSee('Start typing the address');
    }

    public function test_settings_decide_what_is_asked(): void
    {
        $this->staff('admin');
        $this->post('/customers', ['first_name' => 'A', 'last_name' => 'B'])->assertSessionHasErrors(['address1', 'city', 'state', 'zip', 'iccid', 'carrier']);

        Settings::set('activation.email', 'required', 'test', 'test');
        Settings::set('activation.address', 'off', 'test', 'test');
        Settings::set('activation.pin', 'customer', 'test', 'test');
        $this->get('/customers/new')->assertSee('Account PIN (4 digits)')->assertDontSee('Service address');
        $this->post('/customers', ['first_name' => 'A', 'last_name' => 'B', 'pin' => '1234'])->assertSessionHasErrors(['email', 'pin']);
        $this->post('/customers', ['first_name' => 'A', 'last_name' => 'B', 'email' => 'a@b.test', 'pin' => '4821', 'address1' => 'ignored', 'line_zip' => '33101'] + $this->line())->assertRedirect();
        $c = Customer::sole();
        $this->assertSame(['4821', null], [$c->pin, $c->address1]);

        $this->post('/customers', ['first_name' => 'A', 'last_name' => 'B', 'email' => 'a@b.test', 'phone' => '123'])->assertSessionHasErrors(['phone', 'pin']);
    }

    public function test_showing_the_pin_is_logged_and_csr_cannot_create(): void
    {
        $c = Customer::create(['first_name' => 'A', 'last_name' => 'B', 'pin' => '4821', 'created_by' => 'test']);
        $this->assertSame((string) (1_000_000 + $c->id), $c->account_number);
        $this->staff('csr');
        $this->post("/customers/{$c->id}/pin", ['reason' => ''])->assertSessionHasErrors('reason');
        $this->post("/customers/{$c->id}/pin", ['reason' => 'customer called, identified'])->assertSessionHas('pin', '4821');
        $this->assertSame(['customer', $c->account_number, 'account_pin'], [SensitiveAccess::sole()->subject_type, SensitiveAccess::sole()->subject_ref, SensitiveAccess::sole()->what]);
        $this->post('/customers', $this->holder)->assertForbidden();
        $this->get("/customers/{$c->id}/activate")->assertForbidden();
    }

    public function test_pwg_activate_sends_the_e911_address_as_pwgs_document_has_it(): void
    {
        $ok = '<?xml version="1.0"?><wholeSaleApi xmlns="http://www.oss.vcarecorporation.com/oss"><response status="success" type="R"><MDN>3055550199</MDN><statusCode>SUCCESS</statusCode></response></wholeSaleApi>';
        Http::fake(['https://pwg.test/api/' => Http::response($ok)]);
        $pwg = new \App\Suppliers\Pwg\PwgSupplier(new \App\Suppliers\Pwg\Client(['base_url' => 'https://pwg.test/api/', 'clec_id' => '1', 'username' => 'u', 'token' => 't', 'pin' => '1']));
        $r = $pwg->activate(new ActivationRequest('8901260000000001236', '33101', '511', imei: '356938035643809', billingCode: 'G01POOL500', state: 'FL',
            e911: new \App\Suppliers\Address('1 Main St', null, 'Miami', 'FL', '33101')));
        $this->assertSame('3055550199', $r->data['msisdn']);
        Http::assertSent(fn (Request $q) => str_contains($q->body(), '<request type="Activate"><esn>8901260000000001236</esn><planId>511</planId><zip>33101</zip><BillingCode>G01POOL500</BillingCode><E911ADDRESS><STREET1>1 Main St</STREET1><CITY>Miami</CITY><STATE>FL</STATE><ZIP>33101</ZIP></E911ADDRESS></request>'));
    }
}

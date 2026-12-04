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

    public function test_admin_creates_an_account_with_a_generated_pin_then_activates_from_it(): void
    {
        $this->staff('admin');
        $this->get('/customers')->assertOk()->assertSee('No customers yet.');    // no search
        $this->get('/lines')->assertOk();
        $this->get('/lines/new')->assertOk();
        $this->get('/customers/new')->assertOk();
        $this->post('/customers', $this->holder)->assertRedirect();
        $this->get('/customers')->assertOk()->assertSee('EM');
        $c = Customer::sole();
        $this->assertSame(['EM'.(1_000_000 + $c->id), '3055550142', 'maria@example.test', 'FL'], [$c->account_number, $c->phone, $c->email, $c->state]);
        $this->assertMatchesRegularExpression('/^\d{4}$/', $c->pin);
        $this->assertFalse(CustomerForm::weak($c->pin));
        $this->assertStringNotContainsString($c->pin, json_encode($c->toArray()));   // never in arrays / JSON

        $this->get("/customers/{$c->id}")->assertOk()->assertSee($c->account_number)->assertSee('1 Main St, Miami, FL 33101')->assertDontSee($c->pin);
        $this->get("/customers/{$c->id}/activate")->assertOk()->assertSee('value="33101"', false);
        $this->get('/customers?q=oneil')->assertOk();
        $this->get('/customers?q=maria')->assertSee($c->account_number);
        $this->get('/lines/new?q=305555')->assertSee('Activate a line')->assertSee($c->account_number);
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
        $this->post('/customers', ['first_name' => 'A', 'last_name' => 'B'])->assertSessionHasErrors(['address1', 'city', 'state', 'zip']);

        Settings::set('activation.email', 'required', 'test', 'test');
        Settings::set('activation.address', 'off', 'test', 'test');
        Settings::set('activation.pin', 'customer', 'test', 'test');
        $this->get('/customers/new')->assertSee('Account PIN (4 digits)')->assertDontSee('Service address');
        $this->post('/customers', ['first_name' => 'A', 'last_name' => 'B', 'pin' => '1234'])->assertSessionHasErrors(['email', 'pin']);
        $this->post('/customers', ['first_name' => 'A', 'last_name' => 'B', 'email' => 'a@b.test', 'pin' => '4821', 'address1' => 'ignored'])->assertRedirect();
        $c = Customer::sole();
        $this->assertSame(['4821', null], [$c->pin, $c->address1]);

        $this->post('/customers', ['first_name' => 'A', 'last_name' => 'B', 'email' => 'a@b.test', 'phone' => '123'])->assertSessionHasErrors(['phone', 'pin']);
    }

    public function test_showing_the_pin_is_logged_and_csr_cannot_create(): void
    {
        $c = Customer::create(['first_name' => 'A', 'last_name' => 'B', 'pin' => '4821', 'created_by' => 'test']);
        $this->staff('csr');
        $this->post("/customers/{$c->id}/pin", ['reason' => ''])->assertSessionHasErrors('reason');
        $this->post("/customers/{$c->id}/pin", ['reason' => 'customer called, identified'])->assertSessionHas('pin', '4821');
        $this->assertSame(['customer', $c->account_number, 'account_pin'], [SensitiveAccess::sole()->subject_type, SensitiveAccess::sole()->subject_ref, SensitiveAccess::sole()->what]);
        $this->post('/customers', $this->holder)->assertForbidden();
        $this->get("/customers/{$c->id}/activate")->assertForbidden();
    }

    public function test_pwg_activate_carries_the_account_holder(): void
    {
        $ok = '<?xml version="1.0"?><wholeSaleApi xmlns="http://www.oss.vcarecorporation.com/oss"><response status="success" type="R"><MDN>3055550199</MDN><statusCode>SUCCESS</statusCode></response></wholeSaleApi>';
        Http::fake(['https://pwg.test/api/' => Http::response($ok)]);
        $pwg = new \App\Suppliers\Pwg\PwgSupplier(new \App\Suppliers\Pwg\Client(['base_url' => 'https://pwg.test/api/', 'clec_id' => '1', 'username' => 'u', 'token' => 't', 'pin' => '1']));
        $r = $pwg->activate(new ActivationRequest('8901260000000001236', '33101', '511', imei: '356938035643809', billingCode: 'G01POOL500', state: 'FL',
            holder: ['first_name' => 'Maria', 'last_name' => "O'Neil", 'address1' => '1 Main St', 'city' => 'Miami']));
        $this->assertSame('3055550199', $r->data['msisdn']);
        Http::assertSent(fn (Request $q) => str_contains($q->body(), '<request type="Activate"><esn>8901260000000001236</esn><imei>356938035643809</imei><planId>511</planId><firstName>Maria</firstName><lastName>O&apos;Neil</lastName><address1>1 Main St</address1><city>Miami</city><state>FL</state><zip>33101</zip><BillingCode>G01POOL500</BillingCode></request>'));
    }
}

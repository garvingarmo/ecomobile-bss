<?php

namespace Tests\Feature\Lines;

use App\Models\Carrier;
use App\Models\CarrierFunction;
use App\Models\Customer;
use App\Models\Line;
use App\Models\PortIn;
use App\Suppliers\ActivationRequest;
use App\Suppliers\Address;
use App\Suppliers\Fake\FakeSupplier;
use App\Suppliers\PortRequest;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Staff\StaffTestCase;

/** Port-in (owner, Dec 8 2026): bring a number from another carrier onto a new BSS line. */
class PortInTest extends StaffTestCase
{
    private array $holder = ['first_name' => 'Maria', 'last_name' => 'Lopez', 'phone' => '(305) 555-0142', 'email' => 'maria@example.test',
        'address1' => '1 Main St', 'city' => 'Miami', 'state' => 'FL', 'zip' => '33101'];

    protected function setUp(): void
    {
        parent::setUp();
        FakeSupplier::$portStatus = [];
        $this->artisan('carriers:setup', ['--apply' => true]);
        $this->artisan('billing-codes:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-billing-codes.json'), '--apply' => true]);
        $this->artisan('carrier-plans:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-plans.json'), '--apply' => true]);
        $this->artisan('plans:load', ['file' => base_path('database/data/ecomobile-plans.json'), '--apply' => true]);
        CarrierFunction::where('carrier_id', Carrier::where('code', 'pwg')->value('id'))->whereIn('function', ['activate', 'port_in', 'restore', 'change_plan', 'billing_code'])->update(['enabled' => true]);
        $this->staff('admin');
    }

    private function line(string $msisdn = '3055550123', array $port = []): array
    {
        return array_merge(['carrier' => 'pwg', 'plan' => \App\Models\Plan::where('code', 'ECO-1GB')->value('id'), 'iccid' => '8901260000000001236', 'paid' => 'cash',
            'port_msisdn' => $msisdn, 'port_account' => '998877', 'port_pin' => '4321'], $port);
    }

    public function test_a_port_in_starts_and_keeps_the_account_pending_until_the_number_arrives(): void
    {
        $this->post('/customers', $this->holder + $this->line())->assertRedirect()->assertSessionHas('ok');

        $line = Line::sole();
        $port = PortIn::sole();
        $this->assertSame(['porting', '3055550123'], [$line->status, $line->msisdn]);
        $this->assertSame(['pending', 'Maria', 'Lopez', 'Maria Lopez', '1 Main St'], [$port->status, $port->first_name, $port->last_name, $port->authorized_by, $port->billing['street1']]);
        $this->assertSame('4321', $port->old_pin);
        $raw = DB::table('port_ins')->first();
        $this->assertStringNotContainsString('4321', (string) $raw->old_pin);        // encrypted
        $this->assertStringNotContainsString('998877', (string) $raw->old_account);
        $this->assertSame('pending', Customer::sole()->status);                     // no account number yet
        $this->assertNull(Customer::sole()->account_number);

        $this->linePage($line)->assertOk()->assertSee('Port-in')->assertSee('In progress')->assertDontSee('4321')->assertDontSee('998877');
        $this->get('/port-ins')->assertOk()->assertSee('(305) 555-0123')->assertSee('Open (1)');

        // Still pending at the carrier.
        $this->artisan('lines:check-ports')->expectsOutputToContain('Checked 1: 0 completed')->assertSuccessful();

        // The old carrier releases the number: the line activates, the account gets its number, the PIN is erased.
        FakeSupplier::$portStatus['3055550123'] = 'COMPLETED';
        $this->artisan('lines:check-ports')->expectsOutputToContain('1 completed');
        $this->assertSame('active', $line->fresh()->status);
        $this->assertNotNull($line->fresh()->paid_through);
        $this->assertSame('completed', $port->fresh()->status);
        $this->assertNull($port->fresh()->old_pin);
        $this->assertNull($port->fresh()->old_account);
        $this->assertSame('active', Customer::sole()->status);
        $this->assertNotNull(Customer::sole()->account_number);
    }

    public function test_a_number_that_cannot_be_ported_keeps_nothing(): void
    {
        $this->from('/customers/new')->post('/customers', $this->holder + $this->line('3055550000'))
            ->assertRedirect('/customers/new')->assertSessionHasErrors('iccid');
        $this->assertSame([0, 0, 0], [Customer::count(), Line::count(), PortIn::count()]);
        $this->assertStringContainsString('cannot be ported in', session('errors')->first('iccid'));
    }

    public function test_port_fields_are_checked(): void
    {
        $this->post('/customers', $this->holder + $this->line('123'))->assertSessionHasErrors('port_msisdn');
        $this->post('/customers', $this->holder + $this->line('3055550123', ['port_first_name' => 'Marí@']))->assertSessionHasErrors('port_first_name');
        $this->post('/customers', $this->holder + $this->line('3055550123', ['port_pin' => '']))->assertSessionHasErrors('port_pin');
        $this->assertSame(0, Customer::count());
    }

    public function test_needs_a_fix_then_fixed_then_cancelled(): void
    {
        $this->post('/customers', $this->holder + $this->line());
        $line = Line::sole();
        FakeSupplier::$portStatus['3055550123'] = 'RESOLUTION REQUIRED';
        $this->post("/lines/{$line->id}/port/check")->assertSessionHas('ok', 'Port-in: Needs a fix.');
        $this->assertStringContainsString('Port-in needs a fix', $line->fresh()->attention);
        $this->get('/port-ins?status=resolution_required')->assertSee('(305) 555-0123');

        $this->post("/lines/{$line->id}/port/fix", ['port_pin' => '9999', 'port_first_name' => 'Maria', 'port_last_name' => 'Lopez Garcia',
            'port_street1' => '2 Bay Rd', 'port_city' => 'Miami', 'port_state' => 'FL', 'port_zip' => '33139', 'port_authorized_by' => 'Maria Lopez'])
            ->assertSessionHas('ok', 'Port-in details sent again.');
        $port = PortIn::sole();
        $this->assertSame(['pending', 'Lopez Garcia', '2 Bay Rd', '9999', '998877'], [$port->status, $port->last_name, $port->billing['street1'], $port->old_pin, $port->old_account]);
        $this->assertNull($line->fresh()->attention);

        $this->post("/lines/{$line->id}/port/cancel", ['reason' => 'customer changed mind'])->assertSessionHas('ok', 'Port-in cancelled.');
        $this->assertSame(['cancelled', null], [$port->fresh()->status, $port->fresh()->old_pin]);
        $this->assertSame(['failed', null], [$line->fresh()->status, $line->fresh()->msisdn]);
    }

    public function test_open_ports_are_cancelled_after_30_days(): void
    {
        $this->post('/customers', $this->holder + $this->line());
        PortIn::query()->update(['created_at' => now()->subDays(31)]);
        $this->artisan('lines:check-ports')->expectsOutputToContain('1 cancelled');
        $this->assertSame('cancelled', PortIn::sole()->status);
        $this->assertStringContainsString('after 30 days', Line::sole()->attention);
    }

    public function test_csr_sees_port_ins_but_cannot_fix_or_cancel(): void
    {
        $this->post('/customers', $this->holder + $this->line());
        $line = Line::sole();
        $this->staff('csr');
        $this->get('/port-ins')->assertOk();
        $this->linePage($line)->assertOk()->assertSee('Check now')->assertDontSee('Fix the port-in');
        $this->post("/lines/{$line->id}/port/cancel", ['reason' => 'test cancel'])->assertForbidden();
    }

    public function test_pwg_port_in_request_is_built_as_pwgs_document_has_it(): void
    {
        $ok = '<?xml version="1.0"?><wholeSaleApi xmlns="http://www.oss.vcarecorporation.com/oss"><response status="success" type="WirelessActivateResponse"><mdn>3055550123</mdn><sim>8901260000000001236</sim><result>SUCCESS</result><description>INTER</description></response></wholeSaleApi>';
        $status = '<?xml version="1.0"?><wholeSaleApi xmlns="http://www.oss.vcarecorporation.com/oss"><response status="success" type="QueryPortInStatusResponse"><mdn>3055550123</mdn><result>SUCCESS</result><description>RESOLUTION REQUIRED</description></response></wholeSaleApi>';
        Http::fake(['https://pwg.test/api/' => Http::sequence()->push($ok)->push($status)]);
        $pwg = new \App\Suppliers\Pwg\PwgSupplier(new \App\Suppliers\Pwg\Client(['base_url' => 'https://pwg.test/api/', 'clec_id' => '1', 'username' => 'u', 'token' => 't', 'pin' => '1']));

        $r = $pwg->portIn(new PortRequest(new ActivationRequest('8901260000000001236', '33101', '511', billingCode: 'G01POOL500',
            e911: new Address('1 Main St', null, 'Miami', 'FL', '33101')), '3055550123', '998877', '4321', 'Maria', 'Lopez',
            new Address('123 N Main St', 'Apt 4', 'Miami', 'FL', '33101'), 'Maria Lopez'));
        $this->assertSame(['3055550123', 'porting', 'INTER'], [$r->data['msisdn'], $r->data['status'], $r->data['description']]);
        Http::assertSent(fn (Request $q) => str_contains($q->body(), '<request type="ActivatePortin"><activityType>Conversion</activityType><esn>8901260000000001236</esn><planId>511</planId><BillingCode>G01POOL500</BillingCode>'
            .'<portInfo><mdn>3055550123</mdn><authorizedBy>Maria Lopez</authorizedBy><billing><firstName>Maria</firstName><lastName>Lopez</lastName>'
            .'<address><streetNumber>123</streetNumber><streetName>N Main St</streetName><streetDirection></streetDirection><line2>Apt 4</line2><city>Miami</city><state>FL</state><zip>33101</zip></address></billing>'
            .'<E911ADDRESS><STREET1>1 Main St</STREET1><CITY>Miami</CITY><STATE>FL</STATE><ZIP>33101</ZIP></E911ADDRESS>'
            .'<oldProvider><account>998877</account><password>4321</password></oldProvider></portInfo></request>'));

        $q = $pwg->queryPortIn('3055550123');
        $this->assertSame(['resolution_required', 'RESOLUTION REQUIRED'], [$q->data['status'], $q->data['description']]);
    }
}

<?php

namespace Tests\Feature\Customers;

use App\Addresses\Usps;
use App\Lines\LineService;
use App\Models\Customer;
use App\Suppliers\Address;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Staff\StaffTestCase;

/** USPS address standardization (owner, Dec 8 2026): customer and E911 addresses in USPS form; never blocks on USPS. */
class UspsAddressTest extends StaffTestCase
{
    private array $form = ['first_name' => 'Maria', 'last_name' => 'Lopez', 'phone' => '6195550142', 'email' => 'maria@example.test',
        'address1' => '2410 south mission road', 'address2' => '', 'city' => 'fallbrook', 'state' => 'ca', 'zip' => '92028'];

    private function customer(): Customer
    {
        return Customer::create(['first_name' => 'Maria', 'last_name' => 'Lopez', 'pin' => '4821', 'created_by' => 'test', 'status' => 'active',
            'address1' => '1 Old St', 'city' => 'Jamul', 'state' => 'CA', 'zip' => '91935']);
    }

    private function keys(): void
    {
        config(['services.usps.key' => 'usps-key', 'services.usps.secret' => 'usps-secret-value', 'services.usps.enabled' => true]);
    }

    private function token(): array
    {
        return ['apis.usps.com/oauth2/*' => Http::response(['access_token' => 'usps-access-token', 'expires_in' => 28800])];
    }

    public function test_without_keys_the_address_is_kept_as_typed_and_usps_is_not_called(): void
    {
        Http::fake();
        $this->staff('admin');
        $c = $this->customer();
        $this->post("/customers/{$c->id}", $this->form)->assertSessionHasNoErrors()->assertSessionHas('ok', 'Customer saved.');
        $this->assertSame('2410 south mission road', $c->fresh()->address1);
        Http::assertNothingSent();
    }

    public function test_a_known_address_is_saved_in_usps_form(): void
    {
        $this->keys();
        Http::fake($this->token() + ['apis.usps.com/addresses/*' => Http::response(['address' => ['streetAddress' => '2410 S MISSION RD',
            'city' => 'FALLBROOK', 'state' => 'CA', 'ZIPCode' => '92028', 'ZIPPlus4' => '1416'], 'additionalInfo' => ['DPVConfirmation' => 'Y']])]);
        $this->staff('admin');
        $c = $this->customer();

        $this->post("/customers/{$c->id}", $this->form)->assertSessionHasNoErrors()->assertSessionHas('ok', 'Customer saved. Address put in USPS form.');
        $this->assertSame(['2410 S MISSION RD', 'FALLBROOK', 'CA', '92028'], [$c->fresh()->address1, $c->fresh()->city, $c->fresh()->state, $c->fresh()->zip]);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'streetAddress=2410') && $r->hasHeader('Authorization', 'Bearer usps-access-token'));

        // The token is cached encrypted, never in clear text.
        $this->assertStringNotContainsString('usps-access-token', (string) Cache::get('usps:token'));

        // The E911 address sent to the carrier is the USPS form too.
        $e = LineService::uspsForm(new Address('2410 south mission road', null, 'fallbrook', 'CA', '92028'));
        $this->assertSame('2410 S MISSION RD', $e->street1);
    }

    public function test_an_unknown_address_needs_use_as_entered(): void
    {
        $this->keys();
        Http::fake($this->token() + ['apis.usps.com/addresses/*' => Http::response(['error' => ['message' => 'Address Not Found.']], 404)]);
        $this->staff('admin');
        $c = $this->customer();

        $this->from("/customers/{$c->id}/edit")->post("/customers/{$c->id}", $this->form)->assertSessionHasErrors('address1');
        $this->assertSame('1 Old St', $c->fresh()->address1);
        $this->from("/customers/{$c->id}/edit")->followingRedirects()->post("/customers/{$c->id}", $this->form)
            ->assertSee('USPS does not know this address')->assertSee('name="address_as_entered"', false);

        $this->post("/customers/{$c->id}", $this->form + ['address_as_entered' => '1'])->assertSessionHasNoErrors()
            ->assertSessionHas('ok', 'Customer saved. Address kept as entered (USPS does not know it).');
        $this->assertSame('2410 south mission road', $c->fresh()->address1);
    }

    public function test_licence_not_approved_keeps_the_address_and_the_test_button_says_so(): void
    {
        $this->keys();
        Http::fake($this->token() + ['apis.usps.com/addresses/*' => Http::response(['error' => ['code' => '403', 'message' => 'Access denied']], 403)]);
        $this->staff('admin');
        $c = $this->customer();

        $this->post("/customers/{$c->id}", $this->form)->assertSessionHasNoErrors();
        $this->assertSame('2410 south mission road', $c->fresh()->address1);

        $this->post('/settings/integrations/usps/test')->assertRedirect();
        $this->get('/settings/integrations/usps')->assertSee('Signed in, licence not approved yet')->assertSee('API Licenses')
            ->assertDontSee('usps-secret-value')->assertDontSee('usps-access-token');
    }

    public function test_the_test_button_reports_a_working_check(): void
    {
        $this->keys();
        Http::fake($this->token() + ['apis.usps.com/addresses/*' => Http::response(['address' => ['streetAddress' => '475 LENFANT PLZ SW',
            'city' => 'WASHINGTON', 'state' => 'DC', 'ZIPCode' => '20260', 'ZIPPlus4' => '0004'], 'additionalInfo' => ['DPVConfirmation' => 'Y']])]);
        $this->staff('admin');
        $this->post('/settings/integrations/usps/test');
        $this->get('/settings/integrations/usps')->assertSee('Address checks work')->assertSee('475 LENFANT PLZ SW, WASHINGTON DC 20260-0004');
        $this->assertSame('ok', Usps::check(['address1' => '475 Lenfant Plaza SW', 'city' => 'Washington', 'state' => 'DC', 'zip' => '20260'])['status']);
    }
}

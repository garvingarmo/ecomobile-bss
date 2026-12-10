<?php

namespace Tests\Feature\Telgoo5;

use App\Models\Carrier;
use App\Models\Customer;
use App\Models\Line;
use App\Models\Plan;
use App\Telgoo5\Mirror;
use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;

/** One profile for every customer: the BSS copy of a Telgoo5 customer (App\Telgoo5\Mirror). */
class Telgoo5MirrorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('carriers:setup', ['--apply' => true]);
        $this->artisan('billing-codes:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-billing-codes.json'), '--apply' => true]);
        $this->artisan('carrier-plans:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-plans.json'), '--apply' => true]);
        $this->artisan('plans:load', ['file' => base_path('database/data/ecomobile-plans.json'), '--apply' => true]);
    }

    private function row(array $over = []): array
    {
        return $over + ['enrollment_id' => 'a5001', 'customer_id' => '9001', 'account_no' => '102718', 'mdn' => '6195550101', 'status' => 'Active', 'carrier' => 'TMB',
            'first_name' => 'ANA', 'last_name' => 'RUIZ', 'email_id' => 'ANA@EXAMPLE.TEST', 'dob' => '1990-02-03', 'pin' => '7391',
            'service_address_one' => '5 Elm St', 'service_city' => 'SAN DIEGO', 'service_state' => 'CA', 'service_zip' => '92101',
            'billing_address_one' => 'PO Box 7', 'billing_city' => 'SAN DIEGO', 'billing_state' => 'CA', 'billing_zip_code' => '92102',
            'plan_code' => 'NOPE', 'plan_name' => 'Old Telgoo5 Plan', 'plan_expiry_date' => '2026-12-28', 'approved_date' => '2025-01-02',
            'wallet_balance' => '4.25', 'bill_to_customer' => '30.00', 'sim' => '8901260000000005001', 'esn_number' => '356000000005001',
            'child_info' => ['A5002' => ['mdn' => '6195550102']]];
    }

    public function test_a_family_is_copied_once_with_its_details_and_telgoo5_wins_on_refresh(): void
    {
        $m = app(Mirror::class);
        $main = $m->sync($this->row());
        $c = $main->customer;
        $this->assertSame(['telgoo5', 'active', 'Ana', 'ana@example.test', '1990-02-03', '7391', '102718', 'A5001', (string) (1_000_000 + $c->id)],
            [$c->managed_by, $c->status, $c->first_name, $c->email, $c->dob->toDateString(), $c->pin, $c->t5_account_number, $c->t5_enrollment_id, $c->account_number]);
        $this->assertSame('PO Box 7', $c->addresses()->where('kind', 'mailing')->value('address1'));
        $this->assertSame(['telgoo5', 'active', 'T5-OTHER', '2026-12-28', 425, 3000, ['members' => ['6195550102']]],
            [$main->managed_by, $main->status, $main->plan->code, $main->paid_through->toDateString(), $main->t5_data['wallet_cents'], $main->t5_data['renewal_cents'], $main->t5_data['family']]);

        // the member joins the main line's account; its own row does not rename the account
        $member = $m->sync(['enrollment_id' => 'A5002', 'customer_id' => '9002', 'mdn' => '6195550102', 'status' => 'Active', 'carrier' => 'TMB', 'first_name' => 'LUIS',
            'last_name' => 'RUIZ', 'plan_code' => (string) Plan::where('kind', 'plan')->value('t5_plan_code'), 'parent_info' => ['telephone_number' => '6195550101']]);
        $this->assertSame([$c->id, 'Ana', 'A5001'], [$member->customer_id, $c->fresh()->first_name, $c->fresh()->t5_enrollment_id]);
        $this->assertSame(1, Customer::count());

        // Telgoo5 wins: a refresh updates the copy and says what changed
        $again = $m->sync($this->row(['status' => 'Suspend', 'plan_expiry_date' => '2027-01-28']));
        $this->assertSame([$main->id, 'suspended', '2027-01-28'], [$again->id, $again->status, $again->paid_through->toDateString()]);
        $this->assertStringContainsString('status', $again->events()->first()->summary);
    }

    public function test_a_past_customer_is_kept_closed_and_a_bss_line_is_only_compared(): void
    {
        $gone = app(Mirror::class)->sync($this->row(['enrollment_id' => 'A6001', 'customer_id' => '9100', 'mdn' => '6195550200', 'status' => 'Inactive',
            'is_disconnected' => 'Y', 'disconnection_date' => '2026-03-01', 'disconnection_reason' => 'Non payment', 'child_info' => []]));
        $this->assertSame(['deactivated', 'closed', '2026-03-01'], [$gone->status, $gone->customer->status, $gone->t5_data['disconnected']]);
        $this->assertNotNull($gone->customer->account_number);

        $c = Customer::create(['first_name' => 'Bss', 'last_name' => 'Owner', 'pin' => '1234', 'created_by' => 'test']);
        $own = Line::create(['customer_id' => $c->id, 'carrier_id' => Carrier::where('code', 'pwg')->value('id'), 'plan_id' => Plan::first()->id, 'msisdn' => '6195550300',
            'iccid' => '8901260000000003000', 'zip' => '92101', 'status' => 'active', 'created_by' => 'test']);
        $r = app(Mirror::class)->sync($this->row(['enrollment_id' => 'A7001', 'customer_id' => '9200', 'mdn' => '6195550300', 'status' => 'Suspend', 'child_info' => []]));
        $own->refresh();
        $this->assertSame([$own->id, 'bss', 'active', 'Bss'], [$r->id, $own->managed_by, $own->status, $c->fresh()->first_name]);
        $this->assertSame(['active', 'suspended'], $own->t5_diff['status']);
    }

    public function test_a_sim_value_that_is_not_an_iccid_is_kept_aside(): void
    {
        $l = app(Mirror::class)->sync($this->row(['enrollment_id' => 'ECWN1278', 'customer_id' => '9300', 'mdn' => '6195550900', 'sim' => '89012600000000012780000001234', 'child_info' => []]));
        $this->assertSame(['', '89012600000000012780000001234'], [$l->iccid, $l->t5_data['sim_as_given']]);
    }

    /** customer_info's own fields: make / model, mailing address, grace, plan price, language, PIN. */
    public function test_customer_info_fields_are_kept(): void
    {
        $l = app(Mirror::class)->sync($this->row(['enrollment_id' => 'A8001', 'customer_id' => '9800', 'mdn' => '6195550800', 'child_info' => [],
            'make_model' => 'APPLE IPHONE 13', 'mailing_address_one' => '9 Mail Rd', 'mailing_city' => 'LA MESA', 'mailing_state' => 'CA', 'mailing_zip' => '91941',
            'plan_grace_expiry_date' => '2027-01-02', 'plan_total_price' => '35.00', 'preferred_language' => 'SPANISH', 'pin' => '2468']));
        $c = $l->customer;
        $this->assertSame(['APPLE IPHONE 13', '2027-01-02', 3500, 'es', '2468', '9 Mail Rd'],
            [$l->make_model, $l->t5_data['grace_until'], $l->t5_data['plan_price_cents'], $c->language, $c->pin, $c->addresses()->where('kind', 'mailing')->value('address1')]);
    }

    public function test_a_device_value_that_is_not_an_imei_is_kept_aside(): void
    {
        $l = app(Mirror::class)->sync($this->row(['enrollment_id' => 'IMA7251', 'customer_id' => '9900', 'mdn' => '6195550990', 'esn_number' => '8901260000000007251', 'child_info' => []]));
        $this->assertSame([null, '8901260000000007251'], [$l->imei, $l->t5_data['esn_as_given']]);
    }

    /** Telgoo5 keeps an old disconnection date after a reconnection: the Active status wins (2066604952). */
    public function test_an_active_line_with_an_old_disconnection_date_stays_in_service(): void
    {
        $l = app(Mirror::class)->sync($this->row(['enrollment_id' => 'A30469', 'customer_id' => '23133', 'mdn' => '2066604952', 'status' => 'Active',
            'is_disconnected' => 'Y', 'disconnection_date' => '2025-08-26', 'child_info' => []]));
        $this->assertSame(['active', '2066604952', 'active'], [$l->status, $l->msisdn, $l->customer->status]);
        $this->assertSame('deactivated', \App\Telgoo5\Bridge::status(['status' => 'Inactive', 'disconnection_date' => '2025-08-26']));
    }

    public function test_each_family_line_keeps_its_own_holder_and_the_profile_shows_them(): void
    {
        $m = app(Mirror::class);
        $main = $m->sync($this->row(['enrollment_id' => 'H1000', 'customer_id' => '31000', 'account_no' => '500100', 'mdn' => '6195551000',
            'first_name' => 'ANNA', 'last_name' => 'TIERNAN', 'email_id' => 'anna@example.com', 'child_info' => ['H1001' => ['mdn' => '6195551001']]]));
        $kid = $m->sync($this->row(['enrollment_id' => 'H1001', 'customer_id' => '31001', 'account_no' => '500101', 'mdn' => '6195551001',
            'first_name' => 'LIAM', 'last_name' => 'TIERNAN', 'email_id' => 'liam@example.com', 'child_info' => [],
            'parent_info' => ['telephone_number' => '6195551000']]));

        $this->assertSame($main->customer_id, $kid->customer_id);
        $this->assertSame('Anna Tiernan', $main->customer->name());   // the member's row does not rename the account
        $this->assertSame(['name' => 'Liam Tiernan', 'email' => 'liam@example.com', 'account_no' => '500101'],
            array_intersect_key($kid->fresh()->holder(), array_flip(['name', 'email', 'account_no'])));
        $this->assertTrue($kid->fresh()->holder()['own']);

        // a refresh keeps what the copy does not set
        $kid->forceFill(['t5_data' => ['netip_account' => '10000897'] + (array) $kid->fresh()->t5_data])->saveQuietly();
        $m->sync($this->row(['enrollment_id' => 'H1001', 'customer_id' => '31001', 'account_no' => '500101', 'mdn' => '6195551001',
            'first_name' => 'LIAM', 'last_name' => 'TIERNAN', 'child_info' => [], 'parent_info' => ['telephone_number' => '6195551000']]));
        $this->assertSame('10000897', $kid->fresh()->t5_data['netip_account']);
    }

    /** Family lines copied on their own accounts come together when the main line (child_info) or a member (parent_info) is refreshed. */
    public function test_family_members_copied_alone_join_the_main_line_account(): void
    {
        $m = app(Mirror::class);
        $kid1 = $m->sync($this->row(['enrollment_id' => 'APT28075', 'customer_id' => '21173', 'mdn' => '2068186390', 'first_name' => 'SHARON', 'child_info' => []]));
        $kid2 = $m->sync($this->row(['enrollment_id' => 'A28891', 'customer_id' => '21845', 'mdn' => '2063519984', 'first_name' => 'RYAN', 'child_info' => []]));
        $main = $m->sync($this->row(['enrollment_id' => 'A30469', 'customer_id' => '23133', 'mdn' => '2066604952', 'first_name' => 'MARK',
            'child_info' => ['APT28075' => ['mdn' => '2068186390'], 'A28891' => ['mdn' => '2063519984']]]));
        $this->assertSame([$main->customer_id, $main->customer_id], [$kid1->fresh()->customer_id, $kid2->fresh()->customer_id]);
        $this->assertSame(['closed', 'closed', 'Mark'], [$kid1->customer->fresh()->status, $kid2->customer->fresh()->status, $main->customer->fresh()->first_name]);

        // and the other way: a member refreshed after the main line, with parent_info
        $kid3 = $m->sync($this->row(['enrollment_id' => 'A40000', 'customer_id' => '24000', 'mdn' => '2065550000', 'first_name' => 'ZOE', 'child_info' => []]));
        $m->sync($this->row(['enrollment_id' => 'A40000', 'customer_id' => '24000', 'mdn' => '2065550000', 'first_name' => 'ZOE', 'child_info' => [],
            'parent_info' => ['telephone_number' => '2066604952']]));
        $this->assertSame($main->customer_id, $kid3->fresh()->customer_id);
        $this->assertSame('Mark', $main->customer->fresh()->first_name);   // a member never renames the account
    }
}

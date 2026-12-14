<?php

namespace Tests\Feature\Staff;

use App\Inventory\SimStatus;
use App\Mail\EsimQrMail;
use App\Models\CallerVerification;
use App\Models\Carrier;
use App\Models\Customer;
use App\Models\CustomerNote;
use App\Models\Line;
use App\Models\Plan;
use App\Models\SensitiveAccess;
use App\Models\Sim;
use App\Models\SimBatch;
use Illuminate\Support\Facades\Mail;

/** Customer profile (owner, Dec 9 2026): caller verification, tabs, notes, notifications, IDs, live status, eSIM QR by email. */
class CustomerProfileTest extends StaffTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('carriers:setup', ['--apply' => true]);
        $this->artisan('billing-codes:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-billing-codes.json'), '--apply' => true]);
        $this->artisan('carrier-plans:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-plans.json'), '--apply' => true]);
        $this->artisan('plans:load', ['file' => base_path('database/data/ecomobile-plans.json'), '--apply' => true]);
    }

    private function line(array $over = []): Line
    {
        $c = Customer::create(['first_name' => 'Maria', 'last_name' => 'Lopez', 'email' => 'maria@example.test', 'phone' => '3055550111', 'address1' => '1 Main St',
            'city' => 'Miami', 'state' => 'FL', 'zip' => '33101', 'pin' => '4821', 'created_by' => 'test']);

        return Line::create($over + ['customer_id' => $c->id, 'carrier_id' => Carrier::where('code', 'pwg')->value('id'), 'plan_id' => Plan::first()->id,
            'msisdn' => '3055550190', 'iccid' => '8901260000000001900', 'imei' => '356000000000190', 'zip' => '33101', 'status' => 'active',
            'paid_through' => now()->addDays(10), 'created_by' => 'test']);
    }

    public function test_details_stay_hidden_until_the_caller_is_verified_by_pin(): void
    {
        $line = $this->line();
        $c = $line->customer;
        $this->assertSame('EN'.(1_000_000 + $line->id), $line->fresh()->enrollment_id);
        $this->staff('csr');

        $this->get(route('staff.customers.show', $c))->assertOk()->assertSee('Maria Lopez')->assertSee('Verify the caller')->assertSee('(305) 555-0190')
            ->assertDontSee('maria@example.test')->assertDontSee('1 Main St')->assertDontSee('8901260000000001900');
        $this->post(route('staff.profile.notes.add', $c), ['type' => 'general', 'body' => 'x'])->assertForbidden();

        $this->post(route('staff.profile.verify', $c), ['method' => 'pin', 'pin' => '1111'])->assertSessionHasErrors('pin');
        $this->assertSame('verify_failed', SensitiveAccess::sole()->what);
        $this->post(route('staff.profile.verify', $c), ['method' => 'pin', 'pin' => '4821'])->assertSessionHas('ok');
        $this->assertSame('pin', CallerVerification::sole()->method);

        $this->get(route('staff.customers.show', $c))->assertOk()->assertSee('maria@example.test')->assertSee('1 Main St')->assertSee('Notification settings')
            ->assertSee('EN'.(1_000_000 + $line->id))->assertSee('Caller verified');
        foreach (['lines', 'billing', 'notes', 'history', 'access'] as $tab) {
            $this->get(route('staff.customers.show', [$c, 'tab' => $tab]))->assertOk();
        }
        $this->get(route('staff.customers.show', [$c, 'tab' => 'lines']))->assertSee('8901260000000001900')->assertSee('Live status')->assertSee('Plan grace');
        $this->get(route('staff.customers.show', [$c, 'tab' => 'access']))->assertSee('Account PIN')->assertSee('Verify Failed');

        $this->post(route('staff.profile.verify.end', $c))->assertSessionHas('ok');
        $this->get(route('staff.customers.show', $c))->assertSee('Verify the caller')->assertDontSee('maria@example.test');
    }

    public function test_a_family_shows_who_uses_each_line(): void
    {
        $main = $this->line();
        $c = $main->customer;
        $this->line(['customer_id' => $c->id, 'msisdn' => '3055550191', 'iccid' => '8901260000000001910', 'imei' => '356000000000191'])
            ->forceFill(['t5_data' => ['holder' => ['name' => 'Liam Lopez', 'email' => 'liam@example.test', 'account_no' => '500101'], 'family' => ['main' => '3055550190']]])->saveQuietly();
        $this->staff('csr');
        $this->post(route('staff.profile.verify', $c), ['method' => 'pin', 'pin' => '4821']);

        $this->get(route('staff.customers.show', [$c, 'tab' => 'lines']))->assertOk()->assertSee('Who uses each line')
            ->assertSee('Maria Lopez')->assertSee('Liam Lopez')->assertSee('liam@example.test')->assertSee('Member');
    }

    public function test_the_customers_page_shows_my_recent_searches_not_every_customer(): void
    {
        $line = $this->line();
        Customer::create(['first_name' => 'Other', 'last_name' => 'Person', 'pin' => '1234', 'created_by' => 'test']);
        $this->staff('csr');

        $this->get(route('staff.customers'))->assertOk()->assertSee('No searches yet')->assertDontSee('Maria Lopez')->assertDontSee('Other Person');
        $this->get(route('staff.customers', ['q' => '(305) 555-0190']))->assertRedirect();
        $this->get(route('staff.customers', ['q' => 'nobody-here']));   // found nothing: not kept

        $this->get(route('staff.customers'))->assertSee('Your recent searches')->assertSee('(305) 555-0190')->assertSee('Maria Lopez')
            ->assertSee(route('staff.customers.show', $line->customer_id))->assertDontSee('nobody-here')->assertDontSee('Other Person');

        $this->staff('csr_manager');   // each staff member sees their own
        $this->get(route('staff.customers'))->assertSee('No searches yet');
    }

    public function test_wrong_pins_are_limited_and_a_look_without_verifying_needs_a_reason(): void
    {
        $c = $this->line()->customer;
        $this->staff('csr');
        for ($i = 0; $i < 5; $i++) {
            $this->post(route('staff.profile.verify', $c), ['method' => 'pin', 'pin' => '0000']);
        }
        $this->post(route('staff.profile.verify', $c), ['method' => 'pin', 'pin' => '4821'])->assertSessionHasErrors('pin');
        $this->assertSame(0, CallerVerification::count());

        $this->post(route('staff.profile.verify', $c), ['method' => 'skipped'])->assertSessionHasErrors('reason');
        $this->post(route('staff.profile.verify', $c), ['method' => 'photo_id', 'id_type' => 'passport'])->assertSessionHas('ok');
        $this->assertSame('passport', CallerVerification::sole()->detail);
    }

    public function test_notes_notifications_and_ids(): void
    {
        $line = $this->line();
        $c = $line->customer;
        $this->staff('csr');
        $this->post(route('staff.profile.verify', $c), ['method' => 'skipped', 'reason' => 'test look']);

        $this->post(route('staff.profile.notes.add', $c), ['type' => 'call', 'body' => 'Asked about roaming', 'line_id' => $line->id, 'pinned' => '1'])->assertRedirect();
        $note = CustomerNote::sole();
        $this->assertTrue($note->pinned);
        $this->get(route('staff.customers.show', $c))->assertSee('Asked about roaming');
        $this->post(route('staff.profile.notes.void', [$c, $note]))->assertRedirect();
        $this->assertNotNull($note->fresh()->voided_at);
        $this->get(route('staff.customers.show', [$c, 'tab' => 'history']))->assertSee('Note · Call (voided)');

        $this->post(route('staff.profile.notifications', $c), ['notify_txn_email' => '1', 'notify_mkt_sms' => '1'])->assertSessionHas('ok');
        $c->refresh();
        $this->assertSame([true, false, false, true], [$c->notify_txn_email, $c->notify_txn_sms, $c->notify_mkt_email, $c->notify_mkt_sms]);

        $this->post(route('staff.profile.identity', $c), ['dob' => '1990-05-01'])->assertForbidden();   // admin only
        $this->staff('admin');
        $this->post(route('staff.profile.verify', $c), ['method' => 'skipped', 'reason' => 'test look']);
        $this->post(route('staff.profile.identity', $c), ['dob' => '1990-05-01', 't5_account_number' => '778899', 't5_enrollment_id' => 'a1001', 'telgoo5' => '1'])->assertSessionHas('ok');
        $c->refresh();
        $this->assertSame(['1990-05-01', '778899', 'A1001', 'telgoo5'], [$c->dob->toDateString(), $c->t5_account_number, $c->t5_enrollment_id, $c->managed_by]);
        $this->post(route('staff.profile.line', [$c, $line]), ['make_model' => 'Apple iPhone 15', 'is_esim' => '1', 'imei' => '356000000000190'])->assertRedirect();
        $this->assertSame(['Apple iPhone 15', true], [$line->fresh()->make_model, $line->fresh()->is_esim]);
        $this->get(route('staff.customers.show', [$c, 'tab' => 'lines']))->assertSee('Apple iPhone 15')->assertSee('Send QR to customer');
    }

    public function test_live_status_asks_the_carrier(): void
    {
        $line = $this->line();
        $c = $line->customer;
        $this->staff('csr');
        $this->post(route('staff.profile.live', [$c, $line]))->assertForbidden();
        $this->post(route('staff.profile.verify', $c), ['method' => 'skipped', 'reason' => 'test look']);
        $this->post(route('staff.profile.live', [$c, $line]))->assertRedirect()->assertSessionHas('live');
        $this->get(route('staff.customers.show', [$c, 'tab' => 'lines', 'line' => $line->id]))->assertSee('At the carrier now')->assertSee('FAKEPLAN')
            ->assertSee('Data usage')->assertSee('WHOADJTH2')->assertSee('IMSI')->assertSee('310260000000101')->assertSee('Features (SOCs) at the carrier (2)');
    }

    public function test_the_esim_qr_is_emailed_to_the_customer_and_logged(): void
    {
        Mail::fake();
        $batch = SimBatch::create(['supplier' => 'pwg', 'network' => 'tmo', 'type' => 'esim', 'reference' => 'e1', 'rows_in_file' => 1, 'rows_added' => 1, 'rows_skipped' => 0, 'imported_by' => 'test']);
        Sim::create(['iccid' => '8901260000000007777', 'supplier' => 'pwg', 'network' => 'tmo', 'type' => 'esim', 'sim_batch_id' => $batch->id,
            'status' => SimStatus::InStock, 'activation_code' => 'LPA:1$smdp.example.test$K2-ABCD-1234']);
        $line = $this->line(['iccid' => '8901260000000007777']);
        $c = $line->customer;
        $this->staff('csr');
        $this->post(route('staff.profile.verify', $c), ['method' => 'pin', 'pin' => '4821']);
        $this->post(route('staff.profile.send-qr', [$c, $line]))->assertSessionHas('ok');
        Mail::assertSent(EsimQrMail::class, fn ($m) => $m->hasTo('maria@example.test') && $m->code === 'LPA:1$smdp.example.test$K2-ABCD-1234');
        $this->assertSame('esim_qr', SensitiveAccess::sole()->what);
        $this->assertSame('esim_qr_sent', $line->events()->first()->event);
        $html = (new EsimQrMail($c, $line, 'LPA:1$smdp.example.test$K2-ABCD-1234'))->render();
        $this->assertStringContainsString('K2-ABCD-1234', $html);
        $this->assertStringNotContainsStringIgnoringCase('telgoo', $html);
    }

    /** Owner, Dec 14 2026: the physical (911) address is changed in the Addresses box, or taken from the mailing address. */
    public function test_the_physical_address_is_changed_from_the_addresses_box(): void
    {
        $c = \App\Models\Customer::create(['first_name' => 'Test', 'last_name' => 'Holder', 'address1' => 'Migration Eco', 'city' => 'La Mesa', 'state' => 'CA', 'zip' => '91941',
            'pin' => '4821', 'created_by' => 'test', 'managed_by' => 'bss']);
        $this->staff('admin');
        $this->post(route('staff.profile.verify', $c), ['method' => 'skipped', 'reason' => 'test look']);
        $this->get(route('staff.customers.show', $c))->assertSee('Physical address (911)')->assertSee('Migration Eco, La Mesa, CA 91941');

        $this->post(route('staff.accounts.addresses.save', [$c, 'mailing']), ['address1' => '10372 Moorpark Street', 'city' => 'Spring Valley', 'state' => 'CA', 'zip' => '91978', 'address_as_entered' => '1']);
        $this->get(route('staff.customers.show', $c))->assertSee('Use as the physical address');
        $a = $c->addresses()->sole();
        $this->post(route('staff.accounts.physical', $c), ['address1' => $a->address1, 'city' => $a->city, 'state' => $a->state, 'zip' => $a->zip, 'address_as_entered' => '1'])
            ->assertSessionHas('ok', fn ($m) => str_contains($m, 'Physical (911) address saved: 10372 Moorpark Street, Spring Valley, CA 91978.'));
        $this->assertSame('10372 Moorpark Street, Spring Valley, CA 91978', $c->fresh()->address());
        $this->assertStringContainsString('from "Migration Eco, La Mesa, CA 91941"', \App\Models\CustomerNote::where('customer_id', $c->id)->latest('id')->value('body'));
        $this->get(route('staff.customers.show', $c))->assertDontSee('Use as the physical address');   // the same now

        $this->post(route('staff.accounts.physical', $c), ['address1' => '', 'city' => 'X'])->assertSessionHasErrors(['address1', 'state', 'zip']);
        $this->staff('csr');
        $this->post(route('staff.accounts.physical', $c), ['address1' => '1 A St', 'city' => 'X', 'state' => 'CA', 'zip' => '91978'])->assertForbidden();
    }
}

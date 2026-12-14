<?php

namespace Tests\Feature\Payments;

use App\Mail\NoticeMail;
use App\Models\Carrier;
use App\Models\Customer;
use App\Models\CustomerCard;
use App\Models\CustomerNotice;
use App\Models\Line;
use App\Models\Plan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Staff\StaffTestCase;

/** Customer receipts and notices (owner, Dec 14 2026): accounts the BSS runs; email now, SMS waiting for a provider. */
class NoticesTest extends StaffTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->artisan('carriers:setup', ['--apply' => true]);
        $this->artisan('billing-codes:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-billing-codes.json'), '--apply' => true]);
        $this->artisan('carrier-plans:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-plans.json'), '--apply' => true]);
        $this->artisan('plans:load', ['file' => base_path('database/data/ecomobile-plans.json'), '--apply' => true]);
        $pwg = Carrier::where('code', 'pwg')->sole();
        $pwg->update(['handled_by' => 'bss', 'settings' => ['suspend_plan' => '888'] + ($pwg->settings ?? [])]);
        \App\Models\CarrierFunction::where('carrier_id', $pwg->id)->whereIn('function', ['renew_plan', 'change_plan', 'billing_code', 'suspend', 'restore'])->update(['enabled' => true]);
        config(['services.stripe' => ['secret_key' => 'sk_test_x', 'publishable_key' => 'pk_test_x', 'enabled' => true, 'timeout' => 30]]);
        Http::fake(['api.stripe.com/*' => Http::response(['id' => 'pi_9', 'status' => 'succeeded'])]);
    }

    private function account(array $over = []): array
    {
        $c = Customer::create($over + ['first_name' => 'Ana', 'last_name' => 'Ruiz', 'email' => 'ana@example.test', 'phone' => '3055550111', 'pin' => '4821',
            'account_number' => '1000001', 'created_by' => 'test', 'state' => 'FL']);
        $line = Line::create(['customer_id' => $c->id, 'carrier_id' => Carrier::where('code', 'pwg')->value('id'), 'plan_id' => Plan::where('code', 'ECO-1GB')->value('id'),
            'msisdn' => '6192480559', 'iccid' => '8901260000000001900', 'zip' => '33101', 'status' => 'active', 'paid_through' => now()->addDays(2), 'created_by' => 'test']);

        return [$c, $line];
    }

    public function test_a_payment_gets_a_receipt_by_email_and_the_sms_waits_for_a_provider(): void
    {
        [$c] = $this->account();
        $this->staff('admin');
        $this->post(route('staff.accounts.payment', $c), ['amount' => '12.50', 'method' => 'cash'])->assertSessionHas('ok');
        Mail::assertSent(NoticeMail::class, fn (NoticeMail $m) => $m->hasTo('ana@example.test') && $m->subjectLine === 'EcoMobile payment receipt'
            && $m->facts['Amount'] === '$12.50' && $m->facts['Paid by'] === 'Cash' && $m->facts['Account balance'] === '$12.50');
        $this->assertSame(['email' => 'sent', 'sms' => 'waiting'], CustomerNotice::pluck('status', 'channel')->all());
        $this->assertStringContainsString('EcoMobile: payment of $12.50 received (Cash)', CustomerNotice::where('channel', 'sms')->sole()->body);
        $this->get(route('staff.customers.show', [$c, 'tab' => 'history']));   // listed in History (rendered without error)

        // a card charge too, with the card and the processor's reference
        $card = CustomerCard::create(['customer_id' => $c->id, 'gateway' => 'stripe', 'token' => 'pm_1', 'customer_token' => 'cus_1', 'brand' => 'Visa', 'last4' => '4242', 'is_primary' => true, 'added_by' => 't']);
        $r = app(\App\Payments\CardCharges::class)->charge($card, 500, 'r-1', 'test');
        $this->assertTrue($r['ok'], $r['message']);
        Mail::assertSent(NoticeMail::class, fn (NoticeMail $m) => ($m->facts['Paid by'] ?? '') === 'Visa •4242' && ($m->facts['Reference'] ?? '') === 'pi_9');
        Mail::assertSent(NoticeMail::class, fn (NoticeMail $m) => ! str_contains(strtolower(json_encode([$m->lines, $m->facts, $m->subjectLine])), 'telgoo'));
    }

    public function test_the_accounts_settings_and_telgoo5_accounts_are_respected(): void
    {
        [$c] = $this->account(['notify_txn_email' => false, 'notify_txn_sms' => false]);
        app(\App\Notices\Notices::class)->payment($c, 100, 'Cash', 'k1');
        Mail::assertNothingSent();
        $this->assertSame(['email' => 'skipped', 'sms' => 'skipped'], CustomerNotice::pluck('status', 'channel')->all());

        // the switch for all customer emails (Settings > Customer notifications)
        [$c2] = [Customer::create(['first_name' => 'B', 'last_name' => 'C', 'email' => 'b@example.test', 'pin' => '1', 'created_by' => 't'])];
        \App\Support\Settings::set('notices.email', false, 'test', 'not yet');
        app(\App\Notices\Notices::class)->payment($c2, 100, 'Cash', 'k3');
        Mail::assertNothingSent();
        $this->assertSame('skipped', CustomerNotice::where('key', 'k3')->where('channel', 'email')->value('status'));
        $this->staff('admin');
        $this->get(route('staff.settings', 'notices'))->assertOk()->assertSee('Send customer emails')->assertSee('Renewal reminder (days before expiry)');

        $t5 = Customer::create(['first_name' => 'T', 'last_name' => 'Five', 'email' => 't5@example.test', 'pin' => '1', 'created_by' => 't', 'managed_by' => 'telgoo5']);
        app(\App\Notices\Notices::class)->payment($t5, 100, 'Cash', 'k2');
        $this->assertSame(0, CustomerNotice::where('customer_id', $t5->id)->count());
        Mail::assertNothingSent();
    }

    public function test_reminders_once_per_period_saying_how_it_is_paid(): void
    {
        [$c, $line] = $this->account();
        $this->artisan('notices:reminders')->assertSuccessful();
        Mail::assertSent(NoticeMail::class, fn (NoticeMail $m) => str_starts_with($m->subjectLine, 'Your EcoMobile plan renews on') && str_contains($m->lines[1], 'Please pay before then'));
        $this->artisan('notices:reminders')->assertSuccessful();
        Mail::assertSentCount(1);   // once per plan period

        // the next period, with autopay on: says autopay will charge the card
        $line->update(['paid_through' => now()->addDays(3)]);
        CustomerCard::create(['customer_id' => $c->id, 'gateway' => 'stripe', 'token' => 'pm_1', 'customer_token' => 'cus_1', 'brand' => 'Visa', 'last4' => '4242', 'is_primary' => true, 'added_by' => 't']);
        $c->update(['autopay' => true]);
        $this->artisan('notices:reminders')->assertSuccessful();
        Mail::assertSent(NoticeMail::class, fn (NoticeMail $m) => str_contains($m->lines[1] ?? '', 'Autopay will charge Visa •4242'));

        \App\Support\Settings::set('notices.reminder_days', 0, 'test', 'off');
        $this->artisan('notices:reminders')->expectsOutputToContain('Renewal reminders are off')->assertSuccessful();
    }

    public function test_renewed_and_suspended_notices_at_expiry(): void
    {
        [$c, $line] = $this->account();
        $price = app(\App\Billing\RenewalPrice::class)->forLine($line)['total'];
        $c->forceFill(['wallet_cents' => $price])->save();
        $this->travel(3)->days();
        $this->artisan('lines:suspend-expired')->assertSuccessful();
        Mail::assertSent(NoticeMail::class, fn (NoticeMail $m) => $m->subjectLine === 'Your EcoMobile plan is renewed' && $m->facts['Paid'] === '$'.number_format($price / 100, 2));

        // the next period unpaid: suspended
        $this->travel(40)->days();
        $this->artisan('lines:suspend-expired')->assertSuccessful();
        $this->assertSame('suspended', $line->fresh()->status);
        Mail::assertSent(NoticeMail::class, fn (NoticeMail $m) => $m->subjectLine === 'Your EcoMobile line is paused');
    }
}

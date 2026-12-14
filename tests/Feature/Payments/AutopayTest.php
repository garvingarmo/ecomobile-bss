<?php

namespace Tests\Feature\Payments;

use App\Models\CardCharge;
use App\Models\Carrier;
use App\Models\Customer;
use App\Models\CustomerCard;
use App\Models\Line;
use App\Models\Plan;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Staff\StaffTestCase;

/** BSS autopay for accounts the BSS runs (owner, Dec 14 2026): the main card pays what the wallet is short of before expiry. */
class AutopayTest extends StaffTestCase
{
    private string $piStatus = 'succeeded';

    private int $charges = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('carriers:setup', ['--apply' => true]);
        $this->artisan('billing-codes:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-billing-codes.json'), '--apply' => true]);
        $this->artisan('carrier-plans:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-plans.json'), '--apply' => true]);
        $this->artisan('plans:load', ['file' => base_path('database/data/ecomobile-plans.json'), '--apply' => true]);
        $pwg = Carrier::where('code', 'pwg')->sole();
        $pwg->update(['handled_by' => 'bss', 'settings' => ['suspend_plan' => '888'] + ($pwg->settings ?? [])]);
        \App\Models\CarrierFunction::where('carrier_id', $pwg->id)->whereIn('function', ['renew_plan', 'change_plan', 'billing_code', 'suspend', 'restore'])->update(['enabled' => true]);
        config(['services.stripe' => ['secret_key' => 'sk_test_x', 'publishable_key' => 'pk_test_x', 'enabled' => true, 'timeout' => 30]]);
        Http::fake(function (Request $r) {
            $this->charges++;

            return $this->piStatus === 'succeeded' ? Http::response(['id' => 'pi_'.$this->charges, 'status' => 'succeeded'])
                : Http::response(['error' => ['message' => 'Your card was declined.']], 402);
        });
    }

    private function account(array $over = [], bool $card = true): array
    {
        $c = Customer::create($over + ['first_name' => 'Ana', 'last_name' => 'Ruiz', 'pin' => '4821', 'account_number' => '1000001', 'autopay' => true, 'created_by' => 'test', 'state' => 'FL']);
        $line = Line::create(['customer_id' => $c->id, 'carrier_id' => Carrier::where('code', 'pwg')->value('id'), 'plan_id' => Plan::where('code', 'ECO-1GB')->value('id'),
            'msisdn' => '6192480559', 'iccid' => '8901260000000001900', 'zip' => '33101', 'status' => 'active', 'paid_through' => now()->addHours(10), 'created_by' => 'test']);
        if ($card) {
            CustomerCard::create(['customer_id' => $c->id, 'gateway' => 'stripe', 'token' => 'pm_1', 'customer_token' => 'cus_1', 'brand' => 'Visa', 'last4' => '4242',
                'exp_month' => 8, 'exp_year' => 2030, 'is_primary' => true, 'added_by' => 'test']);
        }

        return [$c, $line];
    }

    public function test_the_main_card_pays_what_the_wallet_is_short_of_once_a_day(): void
    {
        [$c, $line] = $this->account();
        $price = app(\App\Billing\RenewalPrice::class)->forLine($line)['total'];
        $c->forceFill(['wallet_cents' => 300])->save();
        $this->artisan('autopay:run')->expectsOutputToContain('Charged 1;')->assertSuccessful();
        $this->assertSame([$price - 300, 'succeeded'], [CardCharge::sole()->amount_cents, CardCharge::sole()->status]);
        $this->assertSame($price, $c->fresh()->wallet_cents);   // the renewal at expiry pays from the wallet
        $this->assertSame('autopay', $line->events()->first()->event);

        $this->artisan('autopay:run')->expectsOutputToContain('Charged 0; wallet already enough 1;')->assertSuccessful();
        $this->assertSame(1, CardCharge::count());
    }

    /** The plan's autopay discount (card) comes off the price before tax, for the autopay charge and the renewal debit. */
    public function test_the_plans_autopay_discount_lowers_the_charge_and_the_renewal(): void
    {
        [$c, $line] = $this->account();
        $full = app(\App\Billing\RenewalPrice::class)->forLine($line);
        Plan::where('code', 'ECO-1GB')->update(['autopay_discount_card_cents' => 200]);
        $line->refresh();
        $auto = app(\App\Billing\RenewalPrice::class)->forLine($line, null, true);
        $this->assertSame([$full['price'] - 200, 200], [$auto['price'], $auto['discount']]);
        $this->assertTrue(\App\Billing\RenewalPrice::autopays($line));

        $this->artisan('autopay:run')->expectsOutputToContain('Charged 1;')->assertSuccessful();
        $this->assertSame($auto['total'], CardCharge::sole()->amount_cents);
        $this->assertSame($auto['total'], $c->fresh()->wallet_cents);

        // at expiry the wallet pays the discounted renewal
        $this->travel(11)->hours();
        $this->artisan('lines:suspend-expired')->assertSuccessful();
        $this->assertSame('active', $line->fresh()->status);
        $this->assertSame(0, $c->fresh()->wallet_cents);
        $debit = \App\Models\WalletEntry::where('customer_id', $c->id)->where('kind', 'debit')->sole();
        $this->assertSame($auto['total'], $debit->amount_cents);
        $this->assertStringContainsString('autopay discount $2.00', (string) $debit->note);

        // without autopay: the full price
        $c->update(['autopay' => false]);
        $this->assertFalse(\App\Billing\RenewalPrice::autopays($line->fresh()));
    }

    public function test_a_declined_card_is_noted_and_tried_again_the_next_day(): void
    {
        [$c, $line] = $this->account();
        $this->piStatus = 'declined';
        $this->artisan('autopay:run')->expectsOutputToContain('declined 1')->assertSuccessful();
        $this->assertStringStartsWith('Autopay: Visa •4242 not charged', $line->fresh()->attention);
        $this->assertSame(0, $c->fresh()->wallet_cents);
        $this->artisan('autopay:run')->assertSuccessful();
        $this->assertSame(1, $this->charges);   // not again the same day
        $this->travel(1)->days();   // the next day
        $line->update(['paid_through' => now()->addHours(5)]);
        $this->piStatus = 'succeeded';
        $this->artisan('autopay:run')->expectsOutputToContain('Charged 1;')->assertSuccessful();
        $this->assertNull($line->fresh()->attention);
    }

    public function test_not_due_off_no_card_and_telgoo5_accounts(): void
    {
        [$c, $line] = $this->account([], false);
        $this->artisan('autopay:run')->expectsOutputToContain('no card 1')->assertSuccessful();
        $this->assertStringStartsWith('Autopay: no card can be charged', $line->fresh()->attention);

        $line->update(['paid_through' => now()->addDays(5), 'attention' => null]);
        CustomerCard::create(['customer_id' => $c->id, 'gateway' => 'stripe', 'token' => 'pm_1', 'customer_token' => 'cus_1', 'last4' => '4242', 'is_primary' => true, 'added_by' => 'test']);
        $this->artisan('autopay:run')->expectsOutputToContain('Charged 0; wallet already enough 0; declined 0; no card 0')->assertSuccessful();   // not due yet

        $line->update(['paid_through' => now()->addHours(3)]);
        $c->update(['managed_by' => 'telgoo5']);
        $this->artisan('autopay:run')->expectsOutputToContain('Charged 0;')->assertSuccessful();
        $c->update(['managed_by' => 'bss', 'autopay' => false]);
        $this->artisan('autopay:run')->expectsOutputToContain('Charged 0;')->assertSuccessful();
        $this->assertSame(0, $this->charges);
    }

    public function test_staff_turn_it_on_only_with_a_chargeable_card(): void
    {
        [$c] = $this->account(['autopay' => false], false);
        $this->staff('csr_manager');
        $this->post(route('staff.profile.verify', $c), ['method' => 'pin', 'pin' => '4821']);
        $this->get(route('staff.customers.show', [$c, 'tab' => 'billing']))->assertOk()->assertSee('Turn autopay on')->assertSee('None yet (add a card');
        $this->post(route('staff.accounts.autopay', $c), ['on' => 1, 'reason' => 'customer asked'])->assertSessionHasErrors('autopay');
        CustomerCard::create(['customer_id' => $c->id, 'gateway' => 'stripe', 'token' => 'pm_1', 'customer_token' => 'cus_1', 'brand' => 'Visa', 'last4' => '4242', 'is_primary' => true, 'added_by' => 'test']);
        $this->post(route('staff.accounts.autopay', $c), ['on' => 1, 'reason' => 'customer asked'])->assertSessionHas('ok');
        $this->assertTrue($c->fresh()->autopay);
        $this->get(route('staff.customers.show', [$c, 'tab' => 'billing']))->assertSee('Visa •4242')->assertSee('Turn autopay off');
        $this->post(route('staff.accounts.autopay', $c), ['on' => 0, 'reason' => 'customer asked'])->assertSessionHas('ok', 'Autopay is off.');
        $this->assertFalse($c->fresh()->autopay);
    }
}

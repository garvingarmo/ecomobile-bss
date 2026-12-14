<?php

namespace Tests\Feature\Payments;

use App\Models\CardCharge;
use App\Models\Customer;
use App\Models\CustomerCard;
use App\Payments\Payflow;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Staff\StaffTestCase;

/** Stripe card entry and charging cards of accounts the BSS runs (owner, Dec 14 2026). */
class StripeAndChargesTest extends StaffTestCase
{
    private array $calls = [];

    private string $piStatus = 'succeeded';

    private string $payflowResult = '0';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.stripe' => ['secret_key' => 'sk_test_not_real', 'publishable_key' => 'pk_test_x', 'enabled' => true, 'timeout' => 30],
            'services.payflow.vendor' => 'eco', 'services.payflow.password' => 'not-real', 'services.payflow.enabled' => true]);
        Http::fake(function (Request $r) {
            $path = (string) parse_url($r->url(), PHP_URL_PATH);
            $this->calls[] = [$r->method(), $path, $r->data(), $r->header('Idempotency-Key')[0] ?? null];
            if (str_contains($r->url(), 'payflowpro')) {
                $f = Payflow::decode($r->body());

                return Http::response($f['TRXTYPE'] === 'S' ? 'RESULT='.$this->payflowResult.'&PNREF=B'.count($this->calls).'NEWREF&RESPMSG='.($this->payflowResult === '0' ? 'Approved' : 'Declined')
                    : 'RESULT=0&PNREF=C1REFUND&RESPMSG=Approved');
            }

            return match (true) {
                $path === '/v1/customers' => Http::response(['id' => 'cus_ABC']),
                $path === '/v1/setup_intents' => Http::response(['id' => 'seti_123', 'client_secret' => 'seti_123_secret_x']),
                $path === '/v1/setup_intents/seti_123' => Http::response(['id' => 'seti_123', 'status' => 'succeeded', 'customer' => 'cus_ABC',
                    'payment_method' => ['id' => 'pm_999', 'billing_details' => ['name' => 'Ana Ruiz', 'address' => ['postal_code' => '33101']],
                        'card' => ['brand' => 'visa', 'last4' => '4242', 'exp_month' => 8, 'exp_year' => 2030, 'checks' => ['address_postal_code_check' => 'pass', 'cvc_check' => 'pass']]]]),
                $path === '/v1/payment_intents' => $this->piStatus === 'succeeded' ? Http::response(['id' => 'pi_555', 'status' => 'succeeded'])
                    : Http::response(['error' => ['message' => 'Your card was declined.', 'payment_intent' => ['id' => 'pi_556']]], 402),
                $path === '/v1/refunds' => Http::response(['id' => 're_1', 'status' => 'succeeded']),
                default => Http::response([], 404),
            };
        });
    }

    private function customer(): Customer
    {
        $c = Customer::create(['first_name' => 'Ana', 'last_name' => 'Ruiz', 'pin' => '4821', 'account_number' => '1000001', 'created_by' => 'test']);
        $this->staff('csr_manager');
        $this->post(route('staff.profile.verify', $c), ['method' => 'pin', 'pin' => '4821']);

        return $c;
    }

    public function test_a_card_is_saved_through_stripe_and_confirmed_with_stripe(): void
    {
        $c = $this->customer();
        $page = $this->get(route('staff.cards.new', $c))->assertOk()->assertSee('data-secret="seti_123_secret_x"', false)->assertSee('https://js.stripe.com/v3/', false)
            ->assertDontSee('name="card_number"', false)->assertSee('test mode');
        $csp = $page->headers->get('Content-Security-Policy');
        $this->assertStringContainsString('script-src \'self\' https://js.stripe.com', $csp);
        $this->assertStringContainsString('connect-src \'self\' https://api.stripe.com', $csp);
        $this->assertEquals(['usage' => 'off_session', 'customer' => 'cus_ABC'], array_intersect_key($this->calls[1][2], ['usage' => 1, 'customer' => 1]));

        $this->post(route('staff.cards.stripe-done'), ['intent' => 'seti_123'])->assertRedirect(route('staff.customers.show', [$c->id, 'tab' => 'billing']))
            ->assertSessionHas('ok', 'Card added: Visa •4242, expires 08/30.');
        $card = CustomerCard::sole();
        $this->assertSame(['stripe', 'pm_999', 'cus_ABC', '33101', 'ZIP pass CVV pass', true], [$card->gateway, $card->token, $card->customer_token, $card->billing_zip, $card->checks, $card->is_primary]);
        // used once
        $this->post(route('staff.cards.stripe-done'), ['intent' => 'seti_123'])->assertRedirect(route('staff.customers'));
        $this->assertSame(1, CustomerCard::count());
        // other pages do not allow Stripe's script
        $this->assertStringNotContainsString('js.stripe.com', $this->get(route('staff.customers.show', $c))->headers->get('Content-Security-Policy'));
    }

    public function test_charging_a_stripe_card_pays_into_the_wallet_once_and_a_refund_takes_it_back(): void
    {
        $c = $this->customer();
        $card = CustomerCard::create(['customer_id' => $c->id, 'gateway' => 'stripe', 'token' => 'pm_999', 'customer_token' => 'cus_ABC', 'brand' => 'Visa', 'last4' => '4242',
            'exp_month' => 8, 'exp_year' => 2030, 'is_primary' => true, 'added_by' => 'test']);
        $this->get(route('staff.customers.show', [$c, 'tab' => 'billing']))->assertSee('Charge a card');
        $this->post(route('staff.cards.charge', $c), ['card' => $card->id, 'amount' => '25', 'ref' => 'form-1'])->assertSessionHas('ok', '$25.00 charged to Visa •4242 and added to the wallet.');
        $pi = collect($this->calls)->firstWhere(1, '/v1/payment_intents');
        $this->assertSame(['2500', 'cus_ABC', 'pm_999', 'true', 'true'], [(string) $pi[2]['amount'], $pi[2]['customer'], $pi[2]['payment_method'], $pi[2]['off_session'], $pi[2]['confirm']]);
        $this->assertNotNull($pi[3]);   // idempotency key
        $this->assertSame(2500, $c->fresh()->wallet_cents);
        $this->assertSame(['succeeded', 'pi_555'], [CardCharge::sole()->status, CardCharge::sole()->gateway_ref]);
        // the same form twice: not charged again
        $this->post(route('staff.cards.charge', $c), ['card' => $card->id, 'amount' => '25', 'ref' => 'form-1'])->assertSessionHas('warn');
        $this->assertSame(1, CardCharge::count());

        $this->post(route('staff.cards.refund', [$c, CardCharge::sole()]), ['amount' => '10', 'reason' => 'overcharged'])->assertSessionHas('ok', '$10.00 refunded to Visa •4242.');
        $this->assertSame([1500, 1000], [$c->fresh()->wallet_cents, CardCharge::sole()->refunded_cents]);
        $this->post(route('staff.cards.refund', [$c, CardCharge::sole()]), ['amount' => '20', 'reason' => 'too much'])->assertSessionHas('warn');   // only $15 left

        // a declined card credits nothing
        $this->piStatus = 'declined';
        $this->post(route('staff.cards.charge', $c), ['card' => $card->id, 'amount' => '5', 'ref' => 'form-2'])->assertSessionHas('warn', 'The card was declined: Your card was declined.');
        $this->assertSame(1500, $c->fresh()->wallet_cents);
        $this->assertSame('failed', CardCharge::latest('id')->first()->status);
    }

    public function test_charging_a_payflow_card_uses_a_reference_sale_and_keeps_the_newest_reference(): void
    {
        $c = $this->customer();
        $card = CustomerCard::create(['customer_id' => $c->id, 'gateway' => 'payflow', 'token' => 'A10E8A0B1C2D', 'brand' => 'Visa', 'last4' => '1111', 'exp_month' => 12, 'exp_year' => 2029, 'added_by' => 'test']);
        $this->post(route('staff.cards.charge', $c), ['card' => $card->id, 'amount' => '10', 'ref' => 'p1'])->assertSessionHas('ok');
        $sale = Payflow::decode(collect(Http::recorded())->map(fn ($x) => $x[0])->first(fn ($r) => str_contains($r->url(), 'payflowpro'))->body());
        $this->assertSame(['S', 'A10E8A0B1C2D', '10.00'], [$sale['TRXTYPE'], $sale['ORIGID'], $sale['AMT']]);
        $this->assertSame(1000, $c->fresh()->wallet_cents);
        $this->assertStringEndsWith('NEWREF', $card->fresh()->token);   // the newest approved sale

        config(['services.payflow.enabled' => false]);
        $this->post(route('staff.cards.charge', $c), ['card' => $card->id, 'amount' => '10', 'ref' => 'p2'])->assertSessionHas('warn');
        $this->assertSame(1, CardCharge::count());
    }

    public function test_a_telgoo5_card_is_never_charged_here(): void
    {
        $c = $this->customer();
        $card = CustomerCard::create(['customer_id' => $c->id, 'gateway' => 'telgoo5', 'token' => '415', 't5_card_id' => '415', 'last4' => '1175', 'added_by' => 'test']);
        $this->post(route('staff.cards.charge', $c), ['card' => $card->id, 'amount' => '10', 'ref' => 't1'])->assertSessionHas('warn', 'This card cannot be charged from the BSS.');
        $this->assertSame([], $this->calls);
    }
}

<?php

namespace Tests\Feature\Payments;

use App\Models\Customer;
use App\Models\CustomerCard;
use App\Payments\Payflow;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Staff\StaffTestCase;

/** Cards through Payflow's secure form (owner, Dec 12 2026): the BSS never gets the card number; it keeps the PNREF. */
class PayflowCardsTest extends StaffTestCase
{
    private array $sent = [];

    private string $origResult = '0';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.payflow.vendor' => 'ecomobile', 'services.payflow.password' => 'not-a-real-password', 'services.payflow.mode' => 'test']);
        Http::fake(function (Request $r) {
            $f = Payflow::decode($r->body());
            $this->sent[] = $f;
            if (($f['CREATESECURETOKEN'] ?? '') === 'Y') {
                return Http::response('RESULT=0&RESPMSG=Approved&SECURETOKEN[25]=9ZQzB7pFmK0aT3xYwL5nR8vCd&SECURETOKENID[32]='.$f['SECURETOKENID']);
            }
            if (($f['TRXTYPE'] ?? '') === 'I') {
                return Http::response('RESULT=0&RESPMSG=Approved&ORIGRESULT='.$this->origResult.'&ACCT=1111&EXPDATE=0728&AMT=0.00');
            }

            return Http::response('RESULT=23&RESPMSG=Invalid account number');
        });
    }

    private function customer(): Customer
    {
        return Customer::create(['first_name' => 'Ana', 'last_name' => 'Ruiz', 'pin' => '4821', 'address1' => '9 Bay Rd', 'zip' => '33101', 'account_number' => '1000099', 'created_by' => 'test']);
    }

    private function open(Customer $c): string
    {
        $this->post(route('staff.profile.verify', $c), ['method' => 'pin', 'pin' => '4821']);
        $page = $this->get(route('staff.cards.new', $c))->assertOk()->assertSee('action="https://pilot-payflowlink.paypal.com"', false)
            ->assertSee('name="ACCT"', false)->assertSee('test mode');
        $this->assertStringContainsString("form-action 'self' https://pilot-payflowlink.paypal.com", $page->headers->get('Content-Security-Policy'));
        $token = $this->sent[0];
        $this->assertSame(['A', '0.00', 'Y', 'TRUE', route('payments.payflow.return')], [$token['TRXTYPE'], $token['AMT'], $token['CREATESECURETOKEN'], $token['SILENTTRAN'], $token['RETURNURL']]);
        $this->assertArrayNotHasKey('ACCT', $token);

        return $token['SECURETOKENID'];
    }

    public function test_a_card_is_verified_by_payflow_and_kept_as_its_reference_only(): void
    {
        $c = $this->customer();
        $this->staff('csr');
        $id = $this->open($c);
        $this->get(route('staff.customers.show', $c))->assertOk();   // other pages keep form-action 'self' only

        // Payflow sends the browser back (no session, no CSRF token)
        $this->app['auth']->forgetGuards();
        $back = $this->post(route('payments.payflow.return'), ['RESULT' => '0', 'RESPMSG' => 'Approved', 'PNREF' => 'A10E8A0B1C2D', 'SECURETOKENID' => $id,
            'ACCT' => '1111', 'EXPDATE' => '0728', 'CARDTYPE' => '0', 'AVSZIP' => 'Y', 'CVV2MATCH' => 'Y', 'BILLTOFIRSTNAME' => 'Ana', 'BILLTOLASTNAME' => 'Ruiz', 'BILLTOZIP' => '33101'])
            ->assertRedirect(route('staff.cards.done', ['id' => $id]))->assertCookieMissing(config('session.cookie'));   // the staff session is left alone
        $this->assertSame(['I', 'A10E8A0B1C2D'], [end($this->sent)['TRXTYPE'], end($this->sent)['ORIGID']]);   // confirmed with Payflow

        $card = CustomerCard::sole();
        $this->assertSame(['payflow', 'A10E8A0B1C2D', 'Visa', '1111', 7, 2028, true, 'AVS ZIP Y CVV Y'],
            [$card->gateway, $card->token, $card->brand, $card->last4, $card->exp_month, $card->exp_year, $card->is_primary, $card->checks]);
        $this->assertStringNotContainsString('A10E8A0B1C2D', (string) DB::table('customer_cards')->value('token'));   // encrypted at rest
        $this->assertStringContainsString('Card added: Visa •1111', $c->notes()->sole()->body);

        $this->staff('csr_manager');
        $this->post(route('staff.profile.verify', $c), ['method' => 'pin', 'pin' => '4821']);
        // the outcome belongs to the staff member who opened the form
        $this->get(route('staff.cards.done', ['id' => $id]))->assertRedirect(route('staff.customers'));
    }

    public function test_the_outcome_page_and_card_actions(): void
    {
        $c = $this->customer();
        $u = $this->staff('csr_manager');
        $id = $this->open($c);
        $this->post(route('payments.payflow.return'), ['RESULT' => '0', 'PNREF' => 'A10E8A0B1C2D', 'SECURETOKENID' => $id, 'ACCT' => '1111', 'EXPDATE' => '0728', 'CARDTYPE' => '1']);
        $this->actingAs($u)->get(route('staff.cards.done', ['id' => $id]))->assertRedirect(route('staff.customers.show', [$c->id, 'tab' => 'billing']))
            ->assertSessionHas('ok', 'Card added: Mastercard •1111, expires 07/28.');
        $this->get(route('staff.customers.show', [$c, 'tab' => 'billing']))->assertOk()->assertSee('Mastercard •1111')->assertSee('Main')->assertDontSee('A10E8A0B1C2D');

        $second = CustomerCard::create(['customer_id' => $c->id, 'gateway' => 'payflow', 'token' => 'B2', 'brand' => 'Visa', 'last4' => '4242', 'added_by' => 'test']);
        $this->post(route('staff.cards.primary', [$c, $second]))->assertSessionHas('ok');
        $this->assertSame([false, true], [CustomerCard::find(1)->is_primary, $second->fresh()->is_primary]);
        $this->post(route('staff.cards.remove', [$c, $second]), ['reason' => 'expired card'])->assertSessionHas('ok');
        $this->assertSame(['removed', true], [$second->fresh()->status, CustomerCard::find(1)->is_primary]);   // the other card is main again
    }

    public function test_a_refused_forged_or_unconfirmed_answer_keeps_no_card(): void
    {
        $c = $this->customer();
        $this->staff('csr');
        $id = $this->open($c);
        // forged: a token ID the BSS never gave
        $this->post(route('payments.payflow.return'), ['RESULT' => '0', 'PNREF' => 'X1', 'SECURETOKENID' => str_repeat('a', 32)]);
        // refused by Payflow
        $this->post(route('payments.payflow.return'), ['RESULT' => '12', 'RESPMSG' => 'Declined', 'SECURETOKENID' => $id]);
        $this->assertSame(0, CustomerCard::count());
        $this->assertStringContainsString('Declined', \Illuminate\Support\Facades\Cache::get('payflow-card-done:'.$id)['message']);
        // used once: a second answer for the same form is refused too
        $this->post(route('payments.payflow.return'), ['RESULT' => '0', 'PNREF' => 'A1', 'SECURETOKENID' => $id]);
        $this->assertSame(0, CustomerCard::count());

        // Payflow does not confirm the PNREF
        $this->origResult = '12';
        $id2 = (function () use ($c) {
            $this->sent = [];

            return $this->open($c);
        })();
        $this->post(route('payments.payflow.return'), ['RESULT' => '0', 'PNREF' => 'A2', 'SECURETOKENID' => $id2, 'ACCT' => '1111']);
        $this->assertSame(0, CustomerCard::count());
    }

    public function test_the_card_form_needs_a_verified_caller(): void
    {
        $c = $this->customer();
        $this->staff('csr');
        $this->get(route('staff.cards.new', $c))->assertForbidden();
        $this->assertSame([], $this->sent);
    }
}

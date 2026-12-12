<?php

namespace Tests\Feature\Payments;

use App\Integrations\IntegrationTester;
use App\Payments\Payflow;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Staff\StaffTestCase;

/** Stripe and Payflow Pro on Settings > Integrations (owner, Dec 12 2026): keys entered there, a read-only Test each. */
class GatewayIntegrationsTest extends StaffTestCase
{
    public function test_stripe_test_reads_the_balance_and_says_live_or_test(): void
    {
        $this->assertSame('Keys missing', app(\App\Payments\Stripe::class)->test()['title']);
        config(['services.stripe.secret_key' => 'sk_test_not_a_real_key', 'services.stripe.publishable_key' => 'pk_test_x']);
        $answer = Http::response(['object' => 'balance', 'livemode' => false, 'available' => []]);
        Http::fake(function () use (&$answer) {
            return $answer;
        });
        $r = app(\App\Payments\Stripe::class)->test();
        $this->assertSame(['ok', 'Connected (test mode)'], [$r['tone'], $r['title']]);
        $this->assertStringContainsString('webhook signing secret', $r['detail']);
        $this->assertStringNotContainsString('sk_test_not_a_real_key', json_encode($r));
        Http::assertSent(fn (Request $q) => $q->hasHeader('Authorization', 'Bearer sk_test_not_a_real_key'));

        $answer = Http::response(['error' => ['message' => 'Invalid API Key provided: sk_test_****']], 401);
        $this->assertSame('Key not accepted', app(\App\Payments\Stripe::class)->test()['title']);
    }

    public function test_payflow_test_checks_the_login_without_a_card(): void
    {
        $this->assertSame('Keys missing', app(Payflow::class)->test()['title']);
        config(['services.payflow.vendor' => 'ecomobile', 'services.payflow.password' => 'not-a-real-password', 'services.payflow.mode' => 'test']);
        $answer = Http::response('RESULT=23&PNREF=A70A0B1C2D3E&RESPMSG=Invalid account number');
        Http::fake(function () use (&$answer) {
            return $answer;
        });
        $r = app(Payflow::class)->test();
        $this->assertSame(['ok', 'Connected (test mode)'], [$r['tone'], $r['title']]);
        Http::assertSent(function (Request $q) {
            $f = Payflow::decode($q->body());

            return $f['TRXTYPE'] === 'A' && $f['AMT'] === '0.00' && ! isset($f['ACCT']) && $f['PWD'] === 'not-a-real-password' && $f['USER'] === 'ecomobile'
                && $q->hasHeader('X-VPS-REQUEST-ID') && $q->url() === 'https://pilot-payflowpro.paypal.com';
        });
        $this->assertStringNotContainsString('not-a-real-password', json_encode($r));

        $answer = Http::response('RESULT=1&RESPMSG=User authentication failed');
        $this->assertSame('Login refused', app(Payflow::class)->test()['title']);
    }

    public function test_payflow_name_values_keep_any_character(): void
    {
        $body = Payflow::encode(['COMMENT1' => 'a&b=c', 'AMT' => '5.00']);
        $this->assertSame('COMMENT1[5]=a&b=c&AMT[4]=5.00', $body);
        $this->assertSame(['COMMENT1' => 'a&b=c', 'AMT' => '5.00'], Payflow::decode($body));
        $this->assertSame(['RESULT' => '0', 'RESPMSG' => 'Approved'], Payflow::decode('RESULT=0&RESPMSG=Approved'));
    }

    public function test_both_are_on_the_integrations_page_with_a_test(): void
    {
        $this->staff('admin');
        $this->get(route('staff.integrations'))->assertOk()->assertSee('Stripe')->assertSee('Payflow Pro');
        config(['services.payflow.vendor' => 'ecomobile', 'services.payflow.password' => 'x']);
        Http::fake(['*' => Http::response('RESULT=23&RESPMSG=Invalid account number')]);
        $this->post(route('staff.integrations.test', 'payflow'))->assertRedirect();
        $this->assertSame('Connected (test mode)', IntegrationTester::last('payflow')['title']);
    }
}

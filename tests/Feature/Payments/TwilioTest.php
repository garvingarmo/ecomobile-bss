<?php

namespace Tests\Feature\Payments;

use App\Models\Customer;
use App\Models\CustomerNotice;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Staff\StaffTestCase;

/** Customer SMS through Twilio (owner, Dec 14 2026). */
class TwilioTest extends StaffTestCase
{
    private array $sent = [];

    private int $status = 201;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['services.twilio' => ['account_sid' => 'ACtest123', 'auth_token' => 'not-a-real-token', 'from' => '+18558258875', 'messaging_service_sid' => null,
            'enabled' => true, 'timeout' => 20]]);
        Http::fake(function (Request $r) {
            if ($r->method() === 'GET') {
                return Http::response(['friendly_name' => 'EcoMobile', 'status' => 'active']);
            }
            $this->sent[] = $r->data();

            return $this->status === 201 ? Http::response(['sid' => 'SM123', 'status' => 'queued'], 201)
                : Http::response(['code' => 21211, 'message' => "The 'To' number is not a valid phone number."], 400);
        });
    }

    public function test_a_notice_is_texted_through_twilio_and_logged(): void
    {
        $c = Customer::create(['first_name' => 'Ana', 'last_name' => 'Ruiz', 'email' => 'ana@example.test', 'phone' => '(305) 555-0111', 'pin' => '1', 'created_by' => 't', 'account_number' => '1000001']);
        app(\App\Notices\Notices::class)->payment($c, 1250, 'Cash', 'k1');
        $this->assertSame(['To' => '+13055550111', 'From' => '+18558258875'], array_intersect_key($this->sent[0], ['To' => 1, 'From' => 1]));
        $this->assertStringContainsString('EcoMobile: payment of $12.50 received', $this->sent[0]['Body']);
        $sms = CustomerNotice::where('channel', 'sms')->sole();
        $this->assertSame(['sent', '3055550111'], [$sms->status, preg_replace('/\D/', '', $sms->to)]);
        $this->assertStringContainsString('SM123', $sms->reason);
        $this->assertStringNotContainsString('not-a-real-token', json_encode(CustomerNotice::all()));

        // refused by Twilio: failed, with Twilio's reason
        $this->status = 400;
        app(\App\Notices\Notices::class)->payment($c, 100, 'Cash', 'k2');
        $this->assertSame('failed', CustomerNotice::where('key', 'k2')->where('channel', 'sms')->value('status'));
        $this->assertStringContainsString('21211', CustomerNotice::where('key', 'k2')->where('channel', 'sms')->value('reason'));

        // off: kept as waiting
        config(['services.twilio.enabled' => false]);
        app(\App\Notices\Notices::class)->payment($c, 100, 'Cash', 'k3');
        $this->assertSame('waiting', CustomerNotice::where('key', 'k3')->where('channel', 'sms')->value('status'));
    }

    public function test_the_integration_and_its_test(): void
    {
        $this->assertSame('Connected', app(\App\Sms\Twilio::class)->test()['title']);
        $this->staff('admin');
        $this->get(route('staff.integrations'))->assertOk()->assertSee('Twilio');
        $this->post(route('staff.integrations.test', 'twilio'))->assertRedirect();
        $this->assertStringContainsString('Sends from +18558258875', \App\Integrations\IntegrationTester::last('twilio')['detail']);
        $this->assertSame([], $this->sent);   // the test sends nothing
    }
}

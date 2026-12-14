<?php

namespace Tests\Feature\Payments;

use App\Mail\MailSetup;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Staff\StaffTestCase;

/** Customer email through SendGrid (owner, Dec 14 2026): set up on Settings > Integrations > SendGrid. */
class MailSetupTest extends StaffTestCase
{
    public function test_sendgrid_is_used_only_when_switched_on_with_a_key_and_a_from_address(): void
    {
        config(['services.sendgrid' => ['api_key' => 'SG.not-real', 'enabled' => true, 'redirect_to' => null], 'mail.from.address' => 'hello@example.com', 'mail.default' => 'smtp']);
        MailSetup::apply();
        $this->assertSame('log', config('mail.default'));   // the placeholder from address: not set up

        config(['mail.from.address' => 'care@ecomobile.test', 'mail.from.name' => 'EcoMobile']);
        MailSetup::apply();
        $this->assertSame(['smtp', 'smtp.sendgrid.net', 587, 'apikey', 'SG.not-real'], [config('mail.default'), config('mail.mailers.smtp.host'),
            config('mail.mailers.smtp.port'), config('mail.mailers.smtp.username'), config('mail.mailers.smtp.password')]);

        config(['services.sendgrid.enabled' => false]);
        MailSetup::apply();
        $this->assertSame('log', config('mail.default'));
    }

    public function test_the_test_reads_the_keys_permissions_and_sends_nothing(): void
    {
        $this->assertSame('Key missing', MailSetup::test()['title']);
        config(['services.sendgrid' => ['api_key' => 'SG.not-real', 'enabled' => true, 'redirect_to' => 'qa@ecomobile.test'], 'mail.from.address' => 'care@ecomobile.test', 'mail.from.name' => 'EcoMobile']);
        $scopes = ['mail.send', 'scopes'];
        Http::fake(function () use (&$scopes) {
            return Http::response(['scopes' => $scopes]);
        });
        $r = MailSetup::test();
        $this->assertSame('Connected', $r['title']);
        $this->assertStringContainsString('Sends as EcoMobile <care@ecomobile.test>', $r['detail']);
        $this->assertStringContainsString('every email goes to qa@ecomobile.test', $r['detail']);
        $scopes = ['scopes'];
        $this->assertSame('Not allowed to send', MailSetup::test()['title']);
        Http::assertSentCount(2);
        Http::assertSent(fn ($req) => $req->url() === 'https://api.sendgrid.com/v3/scopes' && $req->method() === 'GET');
    }

    public function test_the_integration_page_takes_a_from_name_and_address(): void
    {
        $u = $this->staff('admin');
        $this->get(route('staff.integrations'))->assertOk()->assertSee('SendGrid');
        $code = app(\App\Staff\TwoFactor::class)->currentCode($u->two_factor_secret);
        $this->post(route('staff.integrations.save', 'sendgrid'), ['settings' => ['from_address' => 'care@ecomobile.test', 'from_name' => 'EcoMobile Portal'],
            'reason' => 'mail setup', 'code' => $code])->assertSessionHasNoErrors();
        $this->post(route('staff.integrations.save', 'sendgrid'), ['settings' => ['from_name' => 'Eco<script>'], 'reason' => 'x test', 'code' => $code])->assertSessionHasErrors('settings.from_name');
    }
}

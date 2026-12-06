<?php

namespace Tests\Feature\Staff;

use App\Http\Middleware\SecurityHeaders;
use App\Models\Carrier;
use App\Models\User;
use App\Suppliers\Suppliers;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** EcoMobile security standard (docs/security-standard.md in the portal repository), as it applies to the BSS. */
class SecurityStandardTest extends StaffTestCase
{
    public function test_pages_and_api_answers_carry_the_security_headers(): void
    {
        $page = $this->get('/login')->assertOk();
        $page->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')->assertHeader('Content-Security-Policy', SecurityHeaders::CSP);
        $this->assertStringContainsString("frame-ancestors 'none'", $page->headers->get('Content-Security-Policy'));
        $this->get('https://bss.test/login')->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');

        $api = $this->getJson('/api/v1/ping');   // refused (unsigned), still with the headers
        $api->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeaderMissing('Content-Security-Policy');
    }

    public function test_in_production_a_live_carrier_never_answers_from_the_fake_adapter(): void
    {
        $this->artisan('carriers:setup', ['--apply' => true]);
        config(['suppliers.pwg.driver' => 'fake']);
        $this->app->detectEnvironment(fn () => 'production');

        try {
            app(Suppliers::class)->get('pwg');   // PWG is live
            $this->fail('expected a refusal');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('SUPPLIER_PWG_DRIVER=live', $e->getMessage());
        }
        $this->assertSame('321', (new Suppliers)->get('321')->code());   // onboarding: the fake adapter is fine
    }

    public function test_turnstile_guards_the_sign_in_when_keys_are_set(): void
    {
        User::factory()->create(['email' => 'ana@example.test', 'password' => 'Right-Password-1', 'role' => 'csr']);
        config(['services.turnstile.site_key' => 'site-key-test', 'services.turnstile.secret_key' => 'secret-test']);
        $this->get('/login')->assertSee('data-action="staff_login"', false)->assertSee('challenges.cloudflare.com/turnstile', false);

        $this->from('/login')->post('/login', ['email' => 'ana@example.test', 'password' => 'Right-Password-1'])
            ->assertSessionHasErrors('email');   // no token

        Http::fake(['challenges.cloudflare.com/*' => Http::sequence()
            ->push(['success' => true, 'action' => 'other_form', 'hostname' => 'localhost'])
            ->push(['success' => true, 'action' => 'staff_login', 'hostname' => 'localhost'])]);
        $this->from('/login')->post('/login', ['email' => 'ana@example.test', 'password' => 'Right-Password-1', 'cf-turnstile-response' => 'tok'])
            ->assertSessionHasErrors('email');   // wrong action
        $this->from('/login')->post('/login', ['email' => 'ana@example.test', 'password' => 'Right-Password-1', 'cf-turnstile-response' => 'tok'])
            ->assertSessionHasNoErrors();
        Http::assertSent(fn (Request $r) => $r['secret'] === 'secret-test' && $r['response'] === 'tok');
    }

    public function test_a_password_change_ends_the_accounts_other_sessions(): void
    {
        $user = $this->staff('csr');
        DB::table('sessions')->insert([
            ['id' => 'other-computer', 'user_id' => $user->id, 'ip_address' => '1.2.3.4', 'user_agent' => 'x', 'payload' => '', 'last_activity' => time()],
            ['id' => 'someone-else', 'user_id' => $user->id + 1, 'ip_address' => '1.2.3.5', 'user_agent' => 'x', 'payload' => '', 'last_activity' => time()],
        ]);
        config(['session.driver' => 'database']);
        $this->post('/password', ['current_password' => 'password', 'password' => 'New-Password-123', 'password_confirmation' => 'New-Password-123'])
            ->assertSessionHasNoErrors();
        $ids = DB::table('sessions')->pluck('id')->all();
        $this->assertNotContains('other-computer', $ids);   // the account's other session ended
        $this->assertContains('someone-else', $ids);         // another account's session untouched
    }
}

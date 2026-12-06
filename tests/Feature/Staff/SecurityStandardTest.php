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

    public function test_no_inline_scripts_so_the_csp_needs_no_unsafe_inline(): void
    {
        $scriptSrc = collect(explode(';', SecurityHeaders::CSP))->first(fn ($d) => str_contains($d, 'script-src'));
        $this->assertStringNotContainsString("'unsafe-inline'", $scriptSrc);
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views'))) as $f) {
            if ($f->isFile()) {
                $html = file_get_contents($f->getPathname());
                $this->assertDoesNotMatchRegularExpression('/<script(?![^>]*\bsrc=)[^>]*>/i', $html, $f->getFilename().' has an inline script');
                $this->assertDoesNotMatchRegularExpression('/\son(submit|click|change|input|load)=/i', $html, $f->getFilename().' has an inline handler');
            }
        }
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

    public function test_the_security_digest_counts_the_days_events_without_secrets(): void
    {
        $dir = sys_get_temp_dir().'/bss-digest-'.getmypid();
        @mkdir($dir);
        $log = $dir.'/laravel-test.log';
        $now = now()->format('Y-m-d H:i:s');
        file_put_contents($log, implode("\n", [
            "[{$now}] testing.WARNING: Staff sign-in refused {\"email\":\"x@example.test\",\"ip\":\"1.2.3.4\"}",
            "[{$now}] testing.WARNING: Turnstile refused {\"action\":\"staff_login\"}",
            '[2020-01-01 00:00:00] testing.WARNING: Staff sign-in refused {"email":"old@example.test"}',
            "[{$now}] testing.INFO: Staff signed in {\"user\":1,\"password\":\"leak\"}",
        ])."\n");
        \App\Models\SensitiveAccess::create(['subject_type' => 'customer', 'subject_ref' => 'EM1000001', 'what' => 'account_pin',
            'by' => 'Ana <ana@example.test>', 'reason' => 'called', 'source' => 'bss']);
        try {
            $this->artisan('security:digest', ['--logs' => $dir])
                ->expectsOutputToContain('Refused staff sign-ins                       1')
                ->expectsOutputToContain('Turnstile refusals                           1')
                ->expectsOutputToContain('Looks at SIM codes / PINs / full answers     1')
                ->expectsOutputToContain('looks by Ana: 1 (account_pin)')
                ->expectsOutputToContain('Nothing that needs a look.')
                ->doesntExpectOutputToContain('leak')
                ->assertSuccessful();
        } finally {
            @unlink($log);
            @rmdir($dir);
        }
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

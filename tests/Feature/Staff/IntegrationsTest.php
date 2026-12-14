<?php

namespace Tests\Feature\Staff;

use App\Integrations\Integrations;
use App\Models\Channel;
use App\Models\Integration;
use App\Models\SettingChange;

/** Settings → Integrations (owner, Dec 6 2026): status and information; secrets stay in .env and are never shown. */
class IntegrationsTest extends StaffTestCase
{
    public function test_only_admin_sees_the_page(): void
    {
        $this->staff('csr');
        $this->get('/settings/integrations')->assertForbidden();
        $this->post('/settings/integrations/pwg', ['reason' => 'test change'])->assertForbidden();
    }

    public function test_the_list_links_to_one_page_per_integration_and_never_shows_key_values(): void
    {
        config(['suppliers.pwg.token' => 'super-secret-token-123', 'suppliers.pwg.username' => null,
            'services.google_maps.key' => 'AIza-secret-maps-key']);
        $this->staff('admin');

        $list = $this->get('/settings/integrations')->assertOk();
        foreach (['pwg', '321', 'apex', 'telispire', 'bc', 'google_maps', 'turnstile', 'api_clients'] as $key) {
            $list->assertSee(route('staff.integrations.show', $key));
            $this->get("/settings/integrations/{$key}")->assertOk();
        }
        $list->assertSee('AT&amp;T APEX', false)->assertDontSee('super-secret-token-123')->assertDontSee('Support email');

        $this->get('/settings/integrations/pwg')->assertSee('Set (22 characters)')->assertSee('Not set')->assertSee('SUPPLIER_PWG_TOKEN')
            ->assertSee('Authenticator code')->assertSee('Support email')->assertDontSee('super-secret-token-123')->assertDontSee('321 Communications');
        // The Maps key is a browser key (limited to bss.ecomobile.com): the address search script carries it on every staff
        // page (owner, Dec 14 2026: every address field has suggestions), and the Test button on its own page; nothing else does.
        $maps = $this->get('/settings/integrations/google_maps')->getContent();
        $this->assertSame(2, substr_count($maps, 'AIza-secret-maps-key'));
        $this->assertSame(1, substr_count($maps, 'data-key="AIza-secret-maps-key" data-callback="bssPlaces"'));
        $this->assertSame(1, substr_count($this->get('/settings/integrations/pwg')->getContent(), 'AIza-secret-maps-key'));   // only in the script
        $this->get('/settings/integrations/nope')->assertNotFound();
    }

    public function test_a_key_entered_on_the_page_is_encrypted_used_and_never_shown(): void
    {
        $user = $this->staff('admin', ['name' => 'Owner']);
        $code = fn () => app(\App\Staff\TwoFactor::class)->currentCode($user->two_factor_secret);
        config(['services.turnstile.secret_key' => null]);

        $this->post('/settings/integrations/turnstile/keys', ['keys' => ['TURNSTILE_SECRET_KEY' => '0x4AAA-the-secret'], 'code' => '000000', 'reason' => 'new widget'])
            ->assertSessionHasErrors('code');
        $this->assertSame(0, Integration::count());
        $this->post('/settings/integrations/turnstile/keys', ['keys' => ['TURNSTILE_SECRET_KEY' => 'has space'], 'code' => $code(), 'reason' => 'new widget'])
            ->assertSessionHasErrors('keys.TURNSTILE_SECRET_KEY');

        \Illuminate\Support\Facades\Cache::flush();   // a code is single-use: allow the current one again in this test
        $this->post('/settings/integrations/turnstile/keys', ['keys' => ['TURNSTILE_SECRET_KEY' => '0x4AAA-the-secret'], 'code' => $code(), 'reason' => 'new widget'])
            ->assertRedirect(route('staff.integrations.show', 'turnstile'))->assertSessionHas('ok');

        $this->assertSame('0x4AAA-the-secret', config('services.turnstile.secret_key'));
        $raw = \Illuminate\Support\Facades\DB::table('integrations')->where('key', 'turnstile')->value('secrets');
        $this->assertStringNotContainsString('0x4AAA', $raw);   // encrypted at rest
        $this->assertStringNotContainsString('0x4AAA', json_encode(\Illuminate\Support\Facades\Cache::get(Integrations::CACHE_KEY)));
        $change = SettingChange::where('key', 'integration.turnstile.TURNSTILE_SECRET_KEY')->sole();
        $this->assertSame(['not set', 'entered on the page (17 characters)'], [$change->old_value, $change->new_value]);

        config(['services.turnstile.secret_key' => null]);   // a new request: applied from the database again
        Integrations::apply();
        $this->assertSame('0x4AAA-the-secret', config('services.turnstile.secret_key'));

        $page = $this->get('/settings/integrations/turnstile')->assertSee('Set (17 characters)')->assertSee('Entered here by Owner');
        $page->assertDontSee('0x4AAA-the-secret');

        // Remove: back to .env (empty here).
        \Illuminate\Support\Facades\Cache::flush();
        $this->post('/settings/integrations/turnstile/keys', ['remove' => ['TURNSTILE_SECRET_KEY' => '1'], 'code' => $code(), 'reason' => 'back to .env'])
            ->assertSessionHasNoErrors();
        $this->assertNull(Integration::where('key', 'turnstile')->sole()->secrets);
        $this->assertSame(2, SettingChange::where('key', 'integration.turnstile.TURNSTILE_SECRET_KEY')->count());
    }

    public function test_a_refused_code_says_why(): void
    {
        $user = $this->staff('admin');
        $tf = app(\App\Staff\TwoFactor::class);
        $g = new \PragmaRX\Google2FA\Google2FA;
        $post = fn (string $code) => $this->post('/settings/integrations/turnstile/keys', ['keys' => ['TURNSTILE_SECRET_KEY' => 'k-1'], 'code' => $code, 'reason' => 'test']);

        $post($tf->currentCode($user->two_factor_secret))->assertSessionHasNoErrors();
        $post($tf->currentCode($user->two_factor_secret))->assertSessionHasErrors(['code' => 'That code was already used (each code works once). Wait for the next code in the app, then try again.']);

        \Illuminate\Support\Facades\Cache::flush();
        $behind = $g->oathTotp($user->two_factor_secret, $g->getTimestamp() - 6);   // a phone 3 minutes slow
        $post($behind)->assertSessionHasErrors('code');
        $this->assertStringContainsString('180 seconds behind', session('errors')->first('code'));

        $post('123456')->assertSessionHasErrors('code');
    }

    public function test_an_api_client_is_created_from_the_page_and_its_secret_shown_once(): void
    {
        $user = $this->staff('admin');
        $code = app(\App\Staff\TwoFactor::class)->currentCode($user->two_factor_secret);

        $this->post('/settings/integrations/api-clients/new', ['code' => 'portal', 'name' => 'Dealer portal', 'auth_code' => '000000', 'reason' => 'connect portal'])
            ->assertSessionHasErrors('auth_code');
        $res = $this->post('/settings/integrations/api-clients/new', ['code' => 'portal', 'name' => 'Dealer portal', 'auth_code' => $code, 'reason' => 'connect portal'])
            ->assertOk()->assertSee('Secret (shown once)');
        $c = Channel::where('code', 'portal')->sole();
        $this->assertStringContainsString('no-store', $res->headers->get('Cache-Control'));
        $res->assertSee($c->secret)->assertSee($c->key_id);
        $this->get('/settings/integrations/api_clients')->assertSee('Dealer portal')->assertDontSee($c->secret);
        $this->assertStringNotContainsString($c->secret, (string) SettingChange::sole()->new_value);
    }

    public function test_a_plain_setting_overrides_env_and_is_logged_with_a_reason(): void
    {
        $this->staff('admin', ['name' => 'Owner']);
        $this->post('/settings/integrations/pwg', [
            'settings' => ['verify_tls' => '1', 'timeout' => '45', 'base_url' => ''],
            'info' => ['support_name' => 'PWG support', 'support_email' => 'support@example.test', 'notes' => 'Account manager: Sam'],
            'reason' => 'PWG fixed the certificate',
        ])->assertRedirect(route('staff.integrations.show', 'pwg'))->assertSessionHas('ok', 'PWG saved.');

        $row = Integration::where('key', 'pwg')->sole();
        $this->assertSame(['verify_tls' => '1', 'timeout' => '45'], $row->settings);   // empty = as in .env, not saved
        $this->assertSame('PWG support', $row->info['support_name']);
        $this->assertSame(5, SettingChange::where('key', 'like', 'integration.pwg.%')->count());
        $this->assertSame('PWG fixed the certificate', SettingChange::where('key', 'integration.pwg.verify_tls')->sole()->reason);

        config(['suppliers.pwg.verify_tls' => false, 'suppliers.pwg.timeout' => 30]);
        Integrations::apply();
        $this->assertTrue(config('suppliers.pwg.verify_tls'));
        $this->assertSame(45, config('suppliers.pwg.timeout'));

        // The same values again: nothing changes, no history.
        $this->post('/settings/integrations/pwg', ['settings' => ['verify_tls' => '1', 'timeout' => '45'],
            'info' => ['support_name' => 'PWG support', 'support_email' => 'support@example.test', 'notes' => 'Account manager: Sam'],
            'reason' => 'again'])->assertSessionHas('ok', 'Nothing changed.');
        $this->assertSame(5, SettingChange::where('key', 'like', 'integration.%')->count());

        $this->get('/settings/integrations/pwg')->assertSee('PWG fixed the certificate')->assertSee('PWG support');
    }

    public function test_values_and_the_reason_are_checked(): void
    {
        $this->staff('admin');
        $this->post('/settings/integrations/pwg', ['settings' => ['timeout' => '5']])->assertSessionHasErrors('reason');
        $this->post('/settings/integrations/pwg', ['settings' => ['base_url' => 'http://plain.example.test'], 'reason' => 'test'])
            ->assertSessionHasErrors('settings.base_url');
        $this->post('/settings/integrations/apex', ['settings' => ['fan' => '1234'], 'reason' => 'test'])->assertSessionHasErrors('settings.fan');
        $this->post('/settings/integrations/apex', ['settings' => ['driver' => 'other'], 'reason' => 'test'])->assertSessionHasErrors('settings.driver');
        $this->post('/settings/integrations/turnstile', ['settings' => ['site_key' => 'bad key<script>'], 'reason' => 'test'])
            ->assertSessionHasErrors('settings.site_key');
        $this->post('/settings/integrations/pwg', ['info' => ['portal_url' => 'http://x.test'], 'reason' => 'test'])->assertSessionHasErrors('info.portal_url');
        $this->post('/settings/integrations/nope', ['reason' => 'test'])->assertNotFound();
        $this->assertSame(0, Integration::count());

        $this->post('/settings/integrations/apex', ['settings' => ['fan' => '12345678', 'environment' => 'uat'], 'reason' => 'FAN from AT&T'])
            ->assertSessionHasNoErrors();
        Integrations::apply();
        $this->assertSame('12345678', config('suppliers.apex.fan'));
    }

    public function test_an_api_client_is_switched_off_and_on_with_a_reason(): void
    {
        $c = Channel::create(['code' => 'portal', 'name' => 'Dealer portal', 'key_id' => 'k_test', 'secret' => 'never-shown-secret', 'active' => true]);
        $this->staff('admin');
        $this->get('/settings/integrations')->assertSee('1 active');
        $this->get('/settings/integrations/api_clients')->assertSee('Dealer portal')->assertDontSee('never-shown-secret');

        $this->post("/settings/integrations/api-clients/{$c->id}", ['active' => 0])->assertSessionHasErrors('reason');
        $this->post("/settings/integrations/api-clients/{$c->id}", ['active' => 0, 'reason' => 'portal key leaked'])
            ->assertSessionHas('ok', 'API client Dealer portal switched off.');
        $this->assertFalse($c->fresh()->active);
        $this->assertSame(['on', 'off', 'portal key leaked'], [SettingChange::sole()->old_value, SettingChange::sole()->new_value, SettingChange::sole()->reason]);
    }

    public function test_the_test_button_checks_each_integration_read_only(): void
    {
        $this->staff('admin');
        \Illuminate\Support\Facades\Http::fake([
            'login.microsoftonline.com/*' => \Illuminate\Support\Facades\Http::response(['access_token' => 'tok-never-shown', 'expires_in' => 3599]),
            'challenges.cloudflare.com/*' => \Illuminate\Support\Facades\Http::sequence()
                ->push(['success' => false, 'error-codes' => ['invalid-input-response']])
                ->push(['success' => false, 'error-codes' => ['invalid-input-secret']]),
        ]);

        // A carrier on test answers: no call.
        config(['suppliers.pwg.driver' => 'fake']);
        $this->post('/settings/integrations/pwg/test')->assertRedirect(route('staff.integrations.show', 'pwg'));
        $this->get('/settings/integrations/pwg')->assertSee('Test answers: no call made');
        config(['suppliers.pwg.driver' => 'live', 'suppliers.pwg.pin' => null]);
        $this->post('/settings/integrations/pwg/test');
        $this->get('/settings/integrations/pwg')->assertSee('Keys missing')->assertSee('PIN.');

        // APEX: token request; the token itself is never shown.
        config(['suppliers.apex.client_id' => 'id', 'suppliers.apex.client_secret' => 'apex-secret-x', 'suppliers.apex.scope' => 'api://x/.default']);
        $this->post('/settings/integrations/apex/test');
        $this->get('/settings/integrations/apex')->assertSee('Token received')->assertDontSee('tok-never-shown')->assertDontSee('apex-secret-x');

        // Turnstile: a dummy answer says whether the secret is known.
        config(['services.turnstile.secret_key' => 'ts-secret', 'services.turnstile.site_key' => 'site']);
        $this->post('/settings/integrations/turnstile/test');
        $this->get('/settings/integrations/turnstile')->assertSee('Secret key accepted');
        $this->post('/settings/integrations/turnstile/test');
        $this->get('/settings/integrations/turnstile')->assertSee('Secret key refused');
        $this->get('/settings/integrations')->assertSee('Secret key refused')->assertSee('Token received');

        // Google Maps: the browser runs the search and reports.
        $this->get('/settings/integrations/google_maps')->assertSee('data-maps-test', false);
        $this->post('/settings/integrations/google_maps/test', ['tone' => 'ok', 'detail' => 'Google answered with 5 address suggestions.']);
        $this->get('/settings/integrations/google_maps')->assertSee('Address search works');

        // every integration has a Test (owner, Dec 10 2026): BlueConnects is reached through Telgoo5
        $this->get('/settings/integrations/bc')->assertSee('Test BlueConnects');
        $this->post('/settings/integrations/bc/test')->assertRedirect();
    }

    public function test_csr_cannot_run_a_test(): void
    {
        $this->staff('csr');
        $this->post('/settings/integrations/turnstile/test')->assertForbidden();
    }

    public function test_telispire_sign_in_check_sends_a_soap_validate_user(): void
    {
        $this->staff('admin');
        config(['suppliers.telispire.username' => 'eco-user', 'suppliers.telispire.password' => 'pa<ss&word']);
        $ok = '<?xml version="1.0" encoding="utf-8"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
            .'<ValidateUserResponse xmlns="urn:telispire:MdnServices"><ValidateUserResult>OK</ValidateUserResult></ValidateUserResponse></soap:Body></soap:Envelope>';
        $fault = '<?xml version="1.0" encoding="utf-8"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
            .'<soap:Fault><faultcode>soap:Server</faultcode><faultstring>Invalid username or password</faultstring></soap:Fault></soap:Body></soap:Envelope>';
        \Illuminate\Support\Facades\Http::fake(['wirelessprovisioning.com/*' => \Illuminate\Support\Facades\Http::sequence()
            ->push($ok, 200, ['Content-Type' => 'text/xml'])->push($fault, 500, ['Content-Type' => 'text/xml'])]);

        $this->post('/settings/integrations/telispire/test');
        $this->get('/settings/integrations/telispire')->assertSee('Signed in')->assertDontSee('pa&lt;ss&amp;word', false)->assertDontSee('eco-user');
        \Illuminate\Support\Facades\Http::assertSent(fn ($r) => $r->hasHeader('SOAPAction', '"urn:telispire:MdnServices/ValidateUser"')
            && str_contains($r->body(), '<password>pa&lt;ss&amp;word</password>') && str_contains($r->body(), '<ValidateUser xmlns="urn:telispire:MdnServices">'));

        $this->post('/settings/integrations/telispire/test');
        $this->get('/settings/integrations/telispire')->assertSee('Sign-in refused')->assertSee('Invalid username or password');
    }

    public function test_api_client_allowed_ips_are_set_with_a_reason_and_checked(): void
    {
        $c = Channel::create(['code' => 'portal', 'name' => 'Dealer portal', 'key_id' => 'k_ip', 'secret' => 's', 'active' => true]);
        $this->staff('admin');
        $this->get('/settings/integrations/api_clients')->assertSee('Any IP address');

        $this->post("/settings/integrations/api-clients/{$c->id}/ips", ['allowed_ips' => "203.0.113.10\nnot-an-ip", 'reason' => 'portal server'])
            ->assertSessionHasErrors('allowed_ips');
        $this->post("/settings/integrations/api-clients/{$c->id}/ips", ['allowed_ips' => "203.0.113.10\n2001:db8::/32", 'reason' => 'portal server'])
            ->assertSessionHas('ok');
        $this->assertSame(['203.0.113.10', '2001:db8::/32'], $c->fresh()->allowed_ips);
        $this->assertSame('portal server', SettingChange::where('key', 'integration.api_clients.portal.allowed_ips')->sole()->reason);
        $this->get('/settings/integrations/api_clients')->assertSee('203.0.113.10, 2001:db8::/32');

        $this->post("/settings/integrations/api-clients/{$c->id}/ips", ['allowed_ips' => '', 'reason' => 'back to any'])->assertSessionHas('ok');
        $this->assertNull($c->fresh()->allowed_ips);
    }
}

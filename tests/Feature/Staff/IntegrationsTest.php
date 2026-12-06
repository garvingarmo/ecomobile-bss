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

    public function test_the_page_shows_each_integration_and_whether_keys_are_set_never_their_values(): void
    {
        config(['suppliers.pwg.token' => 'super-secret-token-123', 'suppliers.pwg.username' => null,
            'services.google_maps.key' => 'AIza-secret-maps-key']);
        $this->staff('admin');

        $page = $this->get('/settings/integrations')->assertOk();
        foreach (['PWG', '321 Communications', 'AT&amp;T APEX', 'BlueConnects', 'Google Maps', 'Cloudflare Turnstile', 'API clients'] as $name) {
            $page->assertSee($name, false);
        }
        $page->assertSee('Set (22 characters)')->assertSee('Not set')->assertSee('SUPPLIER_PWG_TOKEN')
            ->assertSee('tools/env-set.php SUPPLIER_PWG_TOKEN')->assertSee('Integrations', false);
        $page->assertDontSee('super-secret-token-123')->assertDontSee('AIza-secret-maps-key');
    }

    public function test_a_plain_setting_overrides_env_and_is_logged_with_a_reason(): void
    {
        $this->staff('admin', ['name' => 'Owner']);
        $this->post('/settings/integrations/pwg', [
            'settings' => ['verify_tls' => '1', 'timeout' => '45', 'base_url' => ''],
            'info' => ['support_name' => 'PWG support', 'support_email' => 'support@example.test', 'notes' => 'Account manager: Sam'],
            'reason' => 'PWG fixed the certificate',
        ])->assertRedirect(route('staff.integrations').'#pwg')->assertSessionHas('ok', 'PWG saved.');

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

        $this->get('/settings/integrations')->assertSee('PWG fixed the certificate')->assertSee('PWG support');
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
        $this->get('/settings/integrations')->assertSee('Dealer portal')->assertSee('1 active')->assertDontSee('never-shown-secret');

        $this->post("/settings/integrations/api-clients/{$c->id}", ['active' => 0])->assertSessionHasErrors('reason');
        $this->post("/settings/integrations/api-clients/{$c->id}", ['active' => 0, 'reason' => 'portal key leaked'])
            ->assertSessionHas('ok', 'API client Dealer portal switched off.');
        $this->assertFalse($c->fresh()->active);
        $this->assertSame(['on', 'off', 'portal key leaked'], [SettingChange::sole()->old_value, SettingChange::sole()->new_value, SettingChange::sole()->reason]);
    }
}

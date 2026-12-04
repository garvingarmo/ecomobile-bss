<?php

namespace Tests\Feature\Staff;

use App\Models\SettingChange;
use App\Models\User;
use App\Staff\TrustedDevices;
use App\Staff\TwoFactor;
use App\Support\Settings;

class SettingsTest extends StaffTestCase
{
    private function form(array $values, string $reason = 'owner decision'): array
    {
        $base = ['security__trusted_device_days' => 90, 'security__login_max_attempts' => 5,
            'security__code_step_minutes' => 10, 'security__password_min_length' => 12, 'security__disable_unused_days' => 60];

        return array_merge($base, $values, ['reason' => $reason]);
    }

    public function test_defaults_until_changed(): void
    {
        $this->assertSame(90, Settings::get('security.trusted_device_days'));
        $this->assertSame(90, TrustedDevices::days());
    }

    public function test_only_admin_sees_and_changes_settings(): void
    {
        $this->staff('csr');
        $this->get('/settings/security')->assertForbidden();
        $this->post('/settings/security', $this->form(['security__trusted_device_days' => 30]))->assertForbidden();

        $this->staff('admin');
        $this->get('/settings/security')->assertOk()->assertSee('Remember a computer for (days)')->assertSee('No changes yet');
    }

    public function test_a_change_takes_effect_and_is_kept_with_who_and_why(): void
    {
        $this->staff('admin', ['name' => 'Owner']);

        $this->post('/settings/security', $this->form(['security__trusted_device_days' => 30], 'shorter for now'))
            ->assertRedirect()->assertSessionHas('ok', 'Saved: Remember a computer for (days).');

        $this->assertSame(30, TrustedDevices::days());
        $change = SettingChange::sole();
        $this->assertSame([90, 30, 'shorter for now'], [$change->old_value, $change->new_value, $change->reason]);
        $this->assertStringContainsString('Owner', $change->by);
        $this->get('/settings/security')->assertSee('shorter for now');

        // Saving the same values changes nothing and adds no history.
        $this->post('/settings/security', $this->form(['security__trusted_device_days' => 30]))->assertSessionHas('ok', 'Nothing changed.');
        $this->assertSame(1, SettingChange::count());
    }

    public function test_limits_and_reason_are_checked(): void
    {
        $this->staff('admin');

        $this->post('/settings/security', $this->form(['security__trusted_device_days' => 400]))->assertSessionHasErrors('security__trusted_device_days');
        $this->post('/settings/security', $this->form(['security__password_min_length' => 'abc']))->assertSessionHasErrors('security__password_min_length');
        $this->post('/settings/security', $this->form([], ''))->assertSessionHasErrors('reason');
        $this->assertSame(0, SettingChange::count());
    }

    public function test_zero_days_switches_remember_this_computer_off(): void
    {
        $this->staff('admin');
        $this->post('/settings/security', $this->form(['security__trusted_device_days' => 0]));
        $this->post('/logout');

        $secret = (new TwoFactor)->newSecret();
        User::factory()->create(['email' => 'ana@example.test', 'password' => 'Right-Password-1'])
            ->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();

        $this->post('/login', ['email' => 'ana@example.test', 'password' => 'Right-Password-1']);
        $this->get('/login/code')->assertDontSee('Remember this computer');
        $response = $this->post('/login/code', ['code' => (new TwoFactor)->currentCode($secret), 'remember' => 1]);
        $this->assertNull($response->getCookie(TrustedDevices::COOKIE));
    }

    public function test_password_length_setting_is_used(): void
    {
        $this->staff('admin');
        $this->post('/settings/security', $this->form(['security__password_min_length' => 20]));
        $this->get('/password')->assertSee('At least 20 characters');
    }
}

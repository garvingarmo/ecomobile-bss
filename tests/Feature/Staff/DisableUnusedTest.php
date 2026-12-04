<?php

namespace Tests\Feature\Staff;

use App\Models\User;
use App\Support\Settings;

class DisableUnusedTest extends StaffTestCase
{
    private function user(string $email, string $role, ?string $lastLogin, string $created = '-200 days'): User
    {
        $u = User::factory()->create(['email' => $email, 'role' => $role]);
        $u->forceFill(['last_login_at' => $lastLogin ? now()->modify($lastLogin) : null, 'created_at' => now()->modify($created)])->save();

        return $u;
    }

    public function test_accounts_unused_for_60_days_are_switched_off_but_never_the_last_admin(): void
    {
        $recent = $this->user('recent@example.test', 'csr', '-10 days');
        $old = $this->user('old@example.test', 'csr', '-61 days');
        $never = $this->user('never@example.test', 'inventory', null);
        $newNever = $this->user('new@example.test', 'csr', null, '-5 days');
        $admin = $this->user('admin1@example.test', 'admin', '-90 days');

        $this->artisan('staff:disable-unused', ['--dry-run' => true])->expectsOutputToContain('Would switch off old@example.test')->assertSuccessful();
        $this->assertTrue($old->fresh()->active);

        $this->artisan('staff:disable-unused')->expectsOutputToContain('kept on, the last active admin')->assertSuccessful();
        $this->assertSame(
            [true, false, false, true, true],
            [$recent->fresh()->active, $old->fresh()->active, $never->fresh()->active, $newNever->fresh()->active, $admin->fresh()->active],
        );
    }

    public function test_an_unused_admin_is_switched_off_when_another_admin_is_active(): void
    {
        $this->user('admin1@example.test', 'admin', '-1 day');
        $stale = $this->user('admin2@example.test', 'admin', '-100 days');
        $this->artisan('staff:disable-unused')->assertSuccessful();
        $this->assertFalse($stale->fresh()->active);
    }

    public function test_zero_days_turns_it_off_and_the_setting_is_on_the_security_page(): void
    {
        $old = $this->user('old@example.test', 'csr', '-400 days');
        Settings::set('security.disable_unused_days', 0, 'test', 'off');
        $this->artisan('staff:disable-unused')->expectsOutputToContain('nothing to do')->assertSuccessful();
        $this->assertTrue($old->fresh()->active);

        $this->staff('admin');
        $this->get('/settings/security')->assertOk()->assertSee('Switch off accounts unused for (days)');
        $this->get('/settings/carriers')->assertOk()->assertSee('Activations when a carrier is paused or down');
    }

    public function test_staff_create_refuses_to_act_on_an_unknown_email(): void
    {
        $this->artisan('staff:create', ['email' => 'nobody@example.test', '--disable' => true])
            ->expectsOutputToContain('No account with the email nobody@example.test')->assertFailed();
        $this->assertSame(0, User::where('email', 'nobody@example.test')->count());
    }
}

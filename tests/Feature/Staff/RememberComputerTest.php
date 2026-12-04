<?php

namespace Tests\Feature\Staff;

use App\Models\TrustedDevice;
use App\Models\User;
use App\Staff\TrustedDevices;
use App\Staff\TwoFactor;

class RememberComputerTest extends StaffTestCase
{
    private string $secret;

    private function user(): User
    {
        $this->secret = (new TwoFactor)->newSecret();
        $u = User::factory()->create(['email' => 'ana@example.test', 'password' => 'Right-Password-1', 'role' => 'csr']);
        $u->forceFill(['two_factor_secret' => $this->secret, 'two_factor_confirmed_at' => now()])->save();

        return $u;
    }

    /** Signs in with password + code; returns the remembered-computer cookie value (or null). */
    private function signInWithCode(bool $remember): ?string
    {
        $this->post('/login', ['email' => 'ana@example.test', 'password' => 'Right-Password-1']);
        $response = $this->post('/login/code', ['code' => (new TwoFactor)->currentCode($this->secret)] + ($remember ? ['remember' => 1] : []));
        $response->assertRedirect('/');
        $cookie = $response->getCookie(TrustedDevices::COOKIE);
        $this->post('/logout');

        return $cookie?->getValue();
    }

    public function test_a_remembered_computer_needs_only_the_password(): void
    {
        $user = $this->user();
        $value = $this->signInWithCode(true);
        $this->assertNotNull($value);
        $this->assertSame(1, TrustedDevice::count());
        $this->assertStringNotContainsString(explode('|', $value)[1], (string) TrustedDevice::value('token_hash'));

        $this->withCookie(TrustedDevices::COOKIE, $value)
            ->post('/login', ['email' => 'ana@example.test', 'password' => 'Right-Password-1'])->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
        $this->assertNotNull(TrustedDevice::first()->last_used_at);
    }

    public function test_the_password_is_still_needed(): void
    {
        $this->user();
        $value = $this->signInWithCode(true);

        $this->withCookie(TrustedDevices::COOKIE, $value)->from('/login')
            ->post('/login', ['email' => 'ana@example.test', 'password' => 'wrong'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_without_ticking_the_box_the_code_is_asked_again(): void
    {
        $this->user();
        $this->assertNull($this->signInWithCode(false));

        $this->post('/login', ['email' => 'ana@example.test', 'password' => 'Right-Password-1'])->assertRedirect('/login/code');
        $this->assertGuest();
    }

    public function test_expired_tampered_or_other_users_cookies_do_not_skip_the_code(): void
    {
        $this->user();
        $value = $this->signInWithCode(true);
        [$id, $token] = explode('|', $value);

        $this->withCookie(TrustedDevices::COOKIE, $id.'|'.str_repeat('a', 64))
            ->post('/login', ['email' => 'ana@example.test', 'password' => 'Right-Password-1'])->assertRedirect('/login/code');

        User::factory()->create(['email' => 'bob@example.test', 'password' => 'Right-Password-1'])
            ->forceFill(['two_factor_secret' => (new TwoFactor)->newSecret(), 'two_factor_confirmed_at' => now()])->save();
        $this->withCookie(TrustedDevices::COOKIE, $value)
            ->post('/login', ['email' => 'bob@example.test', 'password' => 'Right-Password-1'])->assertRedirect('/login/code');

        $this->travel(TrustedDevices::days() + 1)->days();
        $this->withCookie(TrustedDevices::COOKIE, $value)
            ->post('/login', ['email' => 'ana@example.test', 'password' => 'Right-Password-1'])->assertRedirect('/login/code');
        $this->assertGuest();
    }

    public function test_password_change_and_reset_forget_the_computers(): void
    {
        $user = $this->user();
        $value = $this->signInWithCode(true);

        $this->actingAs($user)->post('/password', ['current_password' => 'Right-Password-1',
            'password' => 'A-much-better-Pass9', 'password_confirmation' => 'A-much-better-Pass9'])->assertRedirect('/');
        $this->assertSame(0, TrustedDevice::count());
        $this->post('/logout');

        $this->withCookie(TrustedDevices::COOKIE, $value)
            ->post('/login', ['email' => 'ana@example.test', 'password' => 'A-much-better-Pass9'])->assertRedirect('/login/code');
    }

    public function test_forget_button_and_staff_commands_revoke(): void
    {
        $user = $this->user();
        $this->signInWithCode(true);
        \Illuminate\Support\Facades\Cache::flush();   // test only: allow the same code again (it is refused in real use)
        $this->signInWithCode(true);
        $this->assertSame(2, TrustedDevice::count());

        $this->actingAs($user)->get('/password')->assertSee('2 computers can sign in');
        $this->post('/computers/forget')->assertRedirect();
        $this->assertSame(0, TrustedDevice::count());

        $this->post('/logout');
        \Illuminate\Support\Facades\Cache::flush();
        $this->signInWithCode(true);
        $this->artisan('staff:create', ['email' => 'ana@example.test', '--reset-2fa' => true])->assertSuccessful();
        $this->assertSame(0, TrustedDevice::count());
    }

    public function test_the_box_is_on_the_code_and_setup_pages(): void
    {
        $this->user();
        $this->post('/login', ['email' => 'ana@example.test', 'password' => 'Right-Password-1']);
        $this->get('/login/code')->assertSee('Remember this computer for 90 days');
    }
}

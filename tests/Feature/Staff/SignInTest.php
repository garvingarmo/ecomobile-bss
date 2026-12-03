<?php

namespace Tests\Feature\Staff;

use App\Models\User;
use App\Staff\TwoFactor;
use Illuminate\Support\Facades\Cache;

class SignInTest extends StaffTestCase
{
    private function user(array $attrs = []): User
    {
        return User::factory()->create(['email' => 'ana@example.test', 'password' => 'Right-Password-1', 'role' => 'csr'] + $attrs);
    }

    public function test_pages_need_a_sign_in(): void
    {
        $this->get('/')->assertRedirect('/login');
        $this->get('/sims/codes')->assertRedirect('/login');
        $this->get('/login')->assertOk()->assertSee('Sign in');
    }

    public function test_wrong_password_and_unknown_email_get_the_same_answer(): void
    {
        $this->user();

        $this->from('/login')->post('/login', ['email' => 'ana@example.test', 'password' => 'wrong'])
            ->assertRedirect('/login')->assertSessionHasErrors(['email' => 'Email or password is wrong.']);
        $this->from('/login')->post('/login', ['email' => 'nobody@example.test', 'password' => 'wrong'])
            ->assertSessionHasErrors(['email' => 'Email or password is wrong.']);
        $this->assertGuest();
    }

    public function test_password_alone_does_not_sign_in(): void
    {
        $user = $this->user();
        $user->forceFill(['two_factor_secret' => (new TwoFactor)->newSecret(), 'two_factor_confirmed_at' => now()])->save();

        $this->post('/login', ['email' => 'ana@example.test', 'password' => 'Right-Password-1'])->assertRedirect('/login/code');
        $this->assertGuest();
        $this->get('/')->assertRedirect('/login');
    }

    public function test_full_sign_in_with_code_and_a_code_cannot_be_reused(): void
    {
        $user = $this->user();
        $secret = (new TwoFactor)->newSecret();
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();

        $this->post('/login', ['email' => 'ANA@example.test', 'password' => 'Right-Password-1']);
        $code = (new TwoFactor)->currentCode($secret);

        $this->post('/login/code', ['code' => '000000'])->assertSessionHasErrors('code');
        $this->assertGuest();

        $this->post('/login/code', ['code' => $code])->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($user->fresh()->last_login_at);

        // Sign out, sign in again: the same code is refused.
        $this->post('/logout')->assertRedirect('/login');
        $this->post('/login', ['email' => 'ana@example.test', 'password' => 'Right-Password-1']);
        $this->post('/login/code', ['code' => $code])->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    public function test_first_sign_in_sets_up_two_factor_then_forces_a_new_password(): void
    {
        $user = $this->user(['must_change_password' => true]);

        $this->post('/login', ['email' => 'ana@example.test', 'password' => 'Right-Password-1'])->assertRedirect('/login/setup');
        $this->get('/login/setup')->assertOk()->assertSee('<svg', false)->assertSee('Set up two-factor');
        $secret = session('staff.setup_secret');

        $this->post('/login/setup', ['code' => '123456'])->assertSessionHasErrors('code');
        $this->post('/login/setup', ['code' => (new TwoFactor)->currentCode($secret)])->assertRedirect('/');
        $this->assertTrue($user->fresh()->hasTwoFactor());
        $this->assertNotSame($secret, \DB::table('users')->value('two_factor_secret'));

        $this->get('/')->assertRedirect('/password');
        $this->get('/sims/lookup')->assertRedirect('/password');

        $this->post('/password', ['current_password' => 'Right-Password-1', 'password' => 'short', 'password_confirmation' => 'short'])
            ->assertSessionHasErrors('password');
        $this->post('/password', ['current_password' => 'Right-Password-1', 'password' => 'A-much-better-Pass9', 'password_confirmation' => 'A-much-better-Pass9'])
            ->assertRedirect('/');
        $this->assertFalse($user->fresh()->must_change_password);
        $this->get('/')->assertOk();
    }

    public function test_too_many_wrong_passwords_are_slowed_down(): void
    {
        $this->user();
        foreach (range(1, 5) as $i) {
            $this->post('/login', ['email' => 'ana@example.test', 'password' => 'wrong']);
        }

        $this->from('/login')->post('/login', ['email' => 'ana@example.test', 'password' => 'Right-Password-1'])
            ->assertSessionHasErrors('email');
        $this->assertStringContainsString('Too many attempts', session('errors')->first('email'));
    }

    public function test_switched_off_account_cannot_sign_in_and_is_signed_out(): void
    {
        $user = $this->staff('csr');
        $user->forceFill(['active' => false])->save();

        $this->get('/')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_the_sign_in_step_expires(): void
    {
        $user = $this->user();
        $user->forceFill(['two_factor_secret' => (new TwoFactor)->newSecret(), 'two_factor_confirmed_at' => now()])->save();
        $this->post('/login', ['email' => 'ana@example.test', 'password' => 'Right-Password-1']);

        $this->travel(11)->minutes();

        $this->get('/login/code')->assertRedirect('/login');
    }
}

<?php

namespace Tests\Feature\Staff;

use App\Models\User;
use App\Staff\TwoFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

abstract class StaffTestCase extends TestCase
{
    use RefreshDatabase;

    /** A signed-in staff member (password + two-factor done). */
    protected function staff(string $role = 'admin', array $attrs = []): User
    {
        $user = User::factory()->create(['role' => $role, 'email' => "{$role}@example.test"] + $attrs);
        $user->forceFill(['two_factor_secret' => (new TwoFactor)->newSecret(), 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($user);

        return $user;
    }
}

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

    /** A line's place: the customer's Lines tab, the caller marked as not verified with a reason (as staff do). */
    protected function linePage(\App\Models\Line $line): \Illuminate\Testing\TestResponse
    {
        if (\App\Models\CallerVerification::current($line->customer, auth()->user()) === null) {   // once: a POST would use up a message waiting to be shown
            $this->post(route('staff.profile.verify', $line->customer_id), ['method' => 'skipped', 'reason' => 'test look']);
        }

        return $this->get(route('staff.customers.show', ['customer' => $line->customer_id, 'tab' => 'lines', 'line' => $line->id]));
    }
}

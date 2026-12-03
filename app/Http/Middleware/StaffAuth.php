<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Staff pages: signed in (password + two-factor), account active, first-sign-in password changed.
 * A staff member is only "signed in" after the two-factor code (see Staff\AuthController).
 */
class StaffAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();

        if ($user === null) {
            return redirect()->guest(route('staff.login'));
        }

        if (! $user->active) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('staff.login')->withErrors(['email' => 'This account is switched off.']);
        }

        if ($user->must_change_password && ! $request->routeIs('staff.password', 'staff.password.save', 'staff.logout')) {
            return redirect()->route('staff.password');
        }

        return $next($request);
    }
}

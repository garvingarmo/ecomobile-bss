<?php

namespace App\Http\Controllers\Staff;

use App\Models\User;
use App\Staff\TrustedDevices;
use App\Staff\TwoFactor;
use App\Support\Settings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

/**
 * Sign-in: email + password, then a two-factor code (first time: set up the authenticator app), then, on the first
 * sign-in, a new password. Only after the code is the staff member signed in.
 */
class AuthController
{
    public function __construct(private readonly TwoFactor $twoFactor, private readonly TrustedDevices $devices) {}

    public function showLogin(): View|RedirectResponse
    {
        return Auth::check() ? redirect()->route('staff.home') : view('staff.auth.login');
    }

    public function login(Request $request): RedirectResponse
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:255'], 'password' => ['required', 'string', 'max:255']]);
        $key = 'staff-login:'.strtolower($data['email']).'|'.$request->ip();

        if (RateLimiter::tooManyAttempts($key, Settings::get('security.login_max_attempts'))) {
            return back()->withInput($request->only('email'))->withErrors(['email' =>
                'Too many attempts. Try again in '.RateLimiter::availableIn($key).' seconds.']);
        }

        if (! \App\Support\Turnstile::passes($request, 'staff_login')) {
            RateLimiter::hit($key, 60);

            return back()->withInput($request->only('email'))->withErrors(['email' => 'The security check did not pass. Try again.']);
        }

        $user = User::where('email', strtolower($data['email']))->first();
        if ($user === null || ! $user->active || ! Hash::check($data['password'], $user->password)) {
            RateLimiter::hit($key, 60);
            Log::warning('Staff sign-in refused', ['email' => $data['email'], 'ip' => $request->ip()]);

            return back()->withInput($request->only('email'))->withErrors(['email' => 'Email or password is wrong.']);
        }

        RateLimiter::clear($key);
        $request->session()->regenerate();

        // A remembered computer skips the code (the password was still checked above).
        if ($user->hasTwoFactor() && $this->devices->trusted($user, $request)) {
            Log::info('Staff sign-in on a remembered computer', ['user' => $user->id, 'ip' => $request->ip()]);

            return $this->signIn($request, $user);
        }

        $request->session()->put(['staff.pending' => $user->id, 'staff.pending_until' => now()->addMinutes(Settings::get('security.code_step_minutes'))->timestamp]);

        return redirect()->route($user->hasTwoFactor() ? 'staff.2fa' : 'staff.2fa.setup');
    }

    public function showTwoFactor(Request $request): View|RedirectResponse
    {
        $user = $this->pending($request);
        if ($user === null) {
            return redirect()->route('staff.login');
        }
        if (! $user->hasTwoFactor()) {
            return redirect()->route('staff.2fa.setup');
        }

        return view('staff.auth.two-factor');
    }

    public function twoFactor(Request $request): RedirectResponse
    {
        $user = $this->pending($request);
        if ($user === null) {
            return redirect()->route('staff.login')->withErrors(['email' => 'Please sign in again.']);
        }

        $request->validate(['code' => ['required', 'string', 'max:10']]);
        $key = "staff-2fa:{$user->id}";
        if (RateLimiter::tooManyAttempts($key, Settings::get('security.login_max_attempts'))) {
            return back()->withErrors(['code' => 'Too many attempts. Try again in '.RateLimiter::availableIn($key).' seconds.']);
        }

        if (! $this->twoFactor->check($user, $request->input('code'))) {
            RateLimiter::hit($key, 60);

            return back()->withErrors(['code' => 'That code is not right, or was already used. Enter the current code from the app.']);
        }

        RateLimiter::clear($key);

        return $this->signIn($request, $user, $request->boolean('remember') && TrustedDevices::enabled());
    }

    public function showSetup(Request $request): View|RedirectResponse
    {
        $user = $this->pending($request);
        if ($user === null) {
            return redirect()->route('staff.login');
        }
        if ($user->hasTwoFactor()) {
            return redirect()->route('staff.2fa');
        }

        $secret = $request->session()->get('staff.setup_secret') ?? $this->twoFactor->newSecret();
        $request->session()->put('staff.setup_secret', $secret);

        return view('staff.auth.setup', [
            'qr' => $this->twoFactor->qrSvg($user->email, $secret),
            'secret' => trim(chunk_split($secret, 4, ' ')),
        ]);
    }

    public function setup(Request $request): RedirectResponse
    {
        $user = $this->pending($request);
        $secret = $request->session()->get('staff.setup_secret');
        if ($user === null || $secret === null || $user->hasTwoFactor()) {
            return redirect()->route('staff.login')->withErrors(['email' => 'Please sign in again.']);
        }

        $request->validate(['code' => ['required', 'string', 'max:10']]);
        if (! $this->twoFactor->checkSetup($secret, $request->input('code'))) {
            return back()->withErrors(['code' => 'That code is not right. Check the time on your phone and enter the current code.']);
        }

        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();
        $request->session()->forget('staff.setup_secret');
        Log::info('Staff two-factor set up', ['user' => $user->id]);

        return $this->signIn($request, $user, $request->boolean('remember') && TrustedDevices::enabled());
    }

    public function showPassword(): View
    {
        return view('staff.auth.password');
    }

    public function savePassword(Request $request): RedirectResponse
    {
        $user = $request->user();
        $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'confirmed', 'different:current_password', Password::min(Settings::get('security.password_min_length'))->letters()->mixedCase()->numbers()],
        ]);

        $user->forceFill(['password' => $request->input('password'), 'must_change_password' => false])->save();
        $request->session()->regenerate();
        // Every other session of this account ends (security standard, section 5).
        if (config('session.driver') === 'database') {
            \Illuminate\Support\Facades\DB::table(config('session.table', 'sessions'))->where('user_id', $user->id)
                ->where('id', '!=', $request->session()->getId())->delete();
        }
        $forgotten = $this->devices->forgetAll($user);

        return redirect()->route('staff.home')->with('ok', 'Password changed.'.($forgotten ? ' Your remembered computers were forgotten: the next sign-in asks for a code.' : ''))
            ->withoutCookie(TrustedDevices::COOKIE);
    }

    public function forgetDevices(Request $request): RedirectResponse
    {
        $n = $this->devices->forgetAll($request->user());

        return back()->with('ok', $n ? "{$n} remembered computer(s) forgotten." : 'No remembered computers.')
            ->withoutCookie(TrustedDevices::COOKIE);
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('staff.login')->with('ok', 'Signed out.');
    }

    private function pending(Request $request): ?User
    {
        $id = $request->session()->get('staff.pending');
        $until = (int) $request->session()->get('staff.pending_until', 0);
        if ($id === null || $until < now()->timestamp) {
            $request->session()->forget(['staff.pending', 'staff.pending_until', 'staff.setup_secret']);

            return null;
        }

        $user = User::find($id);

        return $user && $user->active ? $user : null;
    }

    private function signIn(Request $request, User $user, bool $remember = false): RedirectResponse
    {
        $request->session()->forget(['staff.pending', 'staff.pending_until']);
        Auth::login($user);
        $request->session()->regenerate();
        $user->forceFill(['last_login_at' => now(), 'last_login_ip' => $request->ip()])->save();
        Log::info('Staff signed in', ['user' => $user->id, 'ip' => $request->ip(), 'remember' => $remember]);

        $response = redirect()->intended(route('staff.home'));

        return $remember ? $response->withCookie($this->devices->remember($user, $request)) : $response;
    }
}

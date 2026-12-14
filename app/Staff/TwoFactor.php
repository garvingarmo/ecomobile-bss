<?php

namespace App\Staff;

use App\Models\User;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Facades\Cache;
use PragmaRX\Google2FA\Google2FA;

/**
 * Two-factor sign-in with an authenticator app (6-digit codes that change every 30 seconds, RFC 6238).
 * A code can be used once: the last accepted time-step per user is remembered.
 */
class TwoFactor
{
    private Google2FA $g2fa;

    public function __construct()
    {
        $this->g2fa = new Google2FA;
    }

    public function newSecret(): string
    {
        return $this->g2fa->generateSecretKey(32);
    }

    /** The QR code to scan in the app, as inline SVG. */
    public function qrSvg(string $email, string $secret): string
    {
        $uri = $this->g2fa->getQRCodeUrl('EcoMobile BSS', $email, $secret);
        $writer = new Writer(new ImageRenderer(new RendererStyle(220, 1), new SvgImageBackEnd));

        return $writer->writeString($uri);
    }

    /** Check a code for a secret not yet saved (first set-up). */
    public function checkSetup(string $secret, string $code): bool
    {
        $code = preg_replace('/\D/', '', $code) ?? '';

        return strlen($code) === 6 && $this->g2fa->verifyKey($secret, $code, 1);
    }

    /**
     * Whether this person is asked for the code on actions (owner, Dec 14 2026): their own choice when set, otherwise
     * their role's (Settings → Security). Sign-in and integration keys always ask (they use check() directly).
     */
    public function actionCodeNeeded(User $user): bool
    {
        return match ($user->action_code) {
            'ask' => true,
            'skip' => false,
            default => (bool) \App\Support\Settings::get('security.action_code.'.(in_array($user->role, User::ROLES, true) ? $user->role : 'csr')),
        };
    }

    /** An action's code: passes when this person is not asked for it, otherwise when the code is right. */
    public function confirmAction(User $user, ?string $code): bool
    {
        return ! $this->actionCodeNeeded($user) || $this->check($user, (string) $code);
    }

    /** Check a sign-in code; refuses a code already used. */
    public function check(User $user, string $code): bool
    {
        $code = preg_replace('/\D/', '', $code) ?? '';
        if (strlen($code) !== 6 || ! $user->hasTwoFactor()) {
            return false;
        }

        $key = "staff-2fa-last:{$user->id}";
        $last = Cache::get($key);
        $step = $this->g2fa->verifyKeyNewer($user->two_factor_secret, $code, $last, 1);
        if ($step === false) {
            return false;
        }

        Cache::put($key, $step === true ? $this->g2fa->getTimestamp() : $step, now()->addMinutes(5));

        return true;
    }

    /**
     * Why a code was refused, in words for the person: already used, or the clocks are apart (the phone's or the
     * server's time is off by more than 30 seconds), or simply not the right code.
     */
    public function whyRefused(User $user, string $code): string
    {
        $code = preg_replace('/\D/', '', $code) ?? '';
        if (strlen($code) !== 6) {
            return 'Enter the 6 digits from your authenticator app.';
        }
        if (! $user->hasTwoFactor()) {
            return 'Your account has no authenticator app set up.';
        }
        $now = $this->g2fa->getTimestamp();
        $last = Cache::get("staff-2fa-last:{$user->id}");
        for ($o = -1; $o <= 1; $o++) {
            if (hash_equals($this->g2fa->oathTotp($user->two_factor_secret, $now + $o), $code) && $last !== null && $now + $o <= $last) {
                return 'That code was already used (each code works once). Wait for the next code in the app, then try again.';
            }
        }
        for ($o = -20; $o <= 20; $o++) {   // up to 10 minutes apart
            if (abs($o) > 1 && hash_equals($this->g2fa->oathTotp($user->two_factor_secret, $now + $o), $code)) {
                \Illuminate\Support\Facades\Log::warning('Authenticator code from another time', ['user' => $user->email, 'seconds_apart' => $o * 30]);

                return 'That code belongs to a time about '.abs($o * 30).' seconds '.($o > 0 ? 'ahead of' : 'behind').' the server\'s clock. '
                    .'Set your phone\'s time to automatic, or ask for the server\'s clock to be checked.';
            }
        }

        return 'That code is not right. Use the current code from the authenticator app set up for this BSS account.';
    }

    /** The current code for a secret (tests only). */
    public function currentCode(string $secret): string
    {
        return $this->g2fa->getCurrentOtp($secret);
    }
}

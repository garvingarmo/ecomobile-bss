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

    /** The current code for a secret (tests only). */
    public function currentCode(string $secret): string
    {
        return $this->g2fa->getCurrentOtp($secret);
    }
}

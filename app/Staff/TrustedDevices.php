<?php

namespace App\Staff;

use App\Models\TrustedDevice;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie as HttpCookie;

/**
 * "Remember this computer": after a correct two-factor code, a computer can be trusted for N days. On that computer the
 * password is still needed, the code is not. The cookie holds a random token (encrypted by Laravel); the server keeps
 * only its hash, so every trusted computer can be revoked (password change, two-factor reset, account switched off).
 */
class TrustedDevices
{
    public const COOKIE = 'bss_trusted';

    public static function days(): int
    {
        return max(1, (int) config('app.trusted_device_days', 90));
    }

    public function remember(User $user, Request $request): HttpCookie
    {
        $token = Str::random(64);
        TrustedDevice::create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $token),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
            'ip' => $request->ip(),
            'expires_at' => now()->addDays(self::days()),
        ]);

        return Cookie::make(self::COOKIE, $user->id.'|'.$token, self::days() * 24 * 60, '/', null,
            config('session.secure'), true, false, 'lax');
    }

    public function trusted(User $user, Request $request): bool
    {
        $value = (string) $request->cookie(self::COOKIE, '');
        [$id, $token] = array_pad(explode('|', $value, 2), 2, '');
        if ((string) $user->id !== $id || strlen($token) !== 64) {
            return false;
        }

        $device = TrustedDevice::where('user_id', $user->id)->where('token_hash', hash('sha256', $token))
            ->where('expires_at', '>', now())->first();
        if ($device === null) {
            return false;
        }

        $device->forceFill(['last_used_at' => now(), 'ip' => $request->ip()])->save();

        return true;
    }

    public function forgetAll(User $user): int
    {
        return TrustedDevice::where('user_id', $user->id)->delete();
    }

    public function count(User $user): int
    {
        return TrustedDevice::where('user_id', $user->id)->where('expires_at', '>', now())->count();
    }
}

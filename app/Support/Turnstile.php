<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Cloudflare Turnstile (security standard, section 5): checked on the server with an action name per form and the
 * site's hostname. Keys in .env (TURNSTILE_SITE_KEY, TURNSTILE_SECRET_KEY). Missing keys or Cloudflare unreachable:
 * logged as errors and the form goes on (staff sign-in still needs the password and two-factor); never silently.
 */
final class Turnstile
{
    public static function siteKey(): ?string
    {
        return config('services.turnstile.site_key') ?: null;
    }

    public static function passes(Request $request, string $action): bool
    {
        $secret = config('services.turnstile.secret_key');
        if (! $secret || ! self::siteKey()) {
            Log::error('Turnstile keys are not set: form not protected', ['action' => $action]);

            return true;
        }
        $token = (string) $request->input('cf-turnstile-response', '');
        if ($token === '') {
            Log::warning('Turnstile refused', ['action' => $action, 'ip' => $request->ip(), 'codes' => ['no-token']]);

            return false;
        }
        try {
            $r = Http::asForm()->timeout(10)->post('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
                'secret' => $secret, 'response' => $token, 'remoteip' => $request->ip(),
            ]);
        } catch (Throwable $e) {
            Log::error('Turnstile check could not reach Cloudflare', ['action' => $action, 'error' => mb_substr($e->getMessage(), 0, 200)]);

            return true;
        }
        if (! $r->successful()) {
            Log::error('Turnstile check failed at Cloudflare', ['action' => $action, 'http' => $r->status()]);

            return true;
        }
        $ok = $r->json('success') === true && $r->json('action') === $action && $r->json('hostname') === $request->getHost();
        if (! $ok) {
            Log::warning('Turnstile refused', ['action' => $action, 'ip' => $request->ip(), 'codes' => $r->json('error-codes'),
                'hostname' => $r->json('hostname'), 'got_action' => $r->json('action')]);
        }

        return $ok;
    }
}

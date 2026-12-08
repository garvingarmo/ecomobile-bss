<?php

namespace App\Addresses;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * USPS address standardization (owner, Dec 8 2026; as in the dealer portal). T-Mobile Wi-Fi Calling only accepts a
 * USPS-formatted, USPS-known 911 address, so customer service addresses and E911 addresses are put in USPS form.
 * USPS Addresses API v3: OAuth client credentials (Settings > Integrations > USPS), then GET /addresses/v3/address.
 *
 * check() returns status:
 *   ok           USPS knows it: 'address' is its standard form (street "2410 S MISSION RD", city, state, ZIP, ZIP+4)
 *   not_found    USPS does not know it (or the building number): 'message' says what to check
 *   unavailable  not set up, licence not approved yet (HTTP 403), refused or no answer: callers go on with the
 *                address as typed; never blocks on USPS
 * plus 'changed' (USPS form differs beyond letter case) and 'note' (building confirmed, apartment / suite not).
 * The free API allows 60 calls an hour: answers are kept 30 days (not found: 1 day). The access token is cached
 * encrypted.
 */
final class Usps
{
    private const TOKEN_KEY = 'usps:token';

    /** USPS's own words for the last refused call (shown by the Test button). */
    public static string $lastError = '';

    public static function ready(): bool
    {
        return (bool) config('services.usps.enabled', true) && config('services.usps.key') && config('services.usps.secret');
    }

    /** @param  array{address1?: ?string, address2?: ?string, city?: ?string, state?: ?string, zip?: ?string}  $a */
    public static function check(array $a): array
    {
        $in = [
            'address1' => trim((string) ($a['address1'] ?? '')), 'address2' => trim((string) ($a['address2'] ?? '')),
            'city' => trim((string) ($a['city'] ?? '')), 'state' => strtoupper(trim((string) ($a['state'] ?? ''))),
            'zip' => substr((string) preg_replace('/\D/', '', (string) ($a['zip'] ?? '')), 0, 5),
        ];
        $none = ['status' => 'unavailable', 'address' => $in + ['zip4' => ''], 'changed' => false, 'note' => '', 'message' => ''];
        if ($in['address1'] === '' || strlen($in['state']) !== 2 || ($in['city'] === '' && strlen($in['zip']) !== 5)) {
            return ['status' => 'not_found', 'message' => 'Enter the street, city, state and ZIP.'] + $none;
        }
        if (! self::ready()) {
            return $none;
        }
        $key = 'usps:addr:'.md5(strtoupper((string) json_encode($in)));
        if (($hit = Cache::get($key)) !== null) {
            return $hit;
        }
        $token = self::token();
        if ($token === null) {
            return $none;
        }
        try {
            $r = Http::timeout(15)->withToken($token)->acceptJson()->get(rtrim((string) config('services.usps.base_url'), '/').'/addresses/v3/address',
                array_filter(['streetAddress' => $in['address1'], 'secondaryAddress' => $in['address2'], 'city' => $in['city'],
                    'state' => $in['state'], 'ZIPCode' => $in['zip']], fn ($v) => $v !== ''));
        } catch (Throwable $e) {
            self::$lastError = 'no answer: '.mb_substr($e->getMessage(), 0, 200);
            Log::warning('USPS address: '.self::$lastError);

            return $none;
        }
        if ($r->status() === 401) {
            Cache::forget(self::TOKEN_KEY);
        }
        if (in_array($r->status(), [400, 404], true)) {
            $res = ['status' => 'not_found', 'message' => 'USPS does not know this address. Check the street name and number, the city and the ZIP'
                .($in['address2'] === '' ? ', and add the apartment or suite if there is one.' : '.')] + $none;
            Cache::put($key, $res, now()->addDay());

            return $res;
        }
        $u = (array) ($r->json('address') ?? []);
        if (! $r->successful() || empty($u['streetAddress'])) {
            self::$lastError = 'HTTP '.$r->status().': '.mb_substr((string) ($r->json('error.message') ?? $r->body()), 0, 300);
            Log::warning('USPS address refused', ['http' => $r->status(), 'error' => mb_substr(self::$lastError, 0, 300)]);

            return $none;
        }
        $dpv = strtoupper((string) ($r->json('additionalInfo.DPVConfirmation') ?? ''));
        if ($dpv === 'N') {
            $res = ['status' => 'not_found', 'message' => 'USPS knows the street but not this building number. Check the street number.'] + $none;
            Cache::put($key, $res, now()->addDay());

            return $res;
        }
        $out = ['address1' => (string) $u['streetAddress'], 'address2' => (string) ($u['secondaryAddress'] ?? ''), 'city' => (string) ($u['city'] ?? $in['city']),
            'state' => (string) ($u['state'] ?? $in['state']), 'zip' => (string) ($u['ZIPCode'] ?? $in['zip']), 'zip4' => (string) ($u['ZIPPlus4'] ?? '')];
        $same = fn ($k) => strcasecmp((string) preg_replace('/\s+/', ' ', $out[$k]), (string) preg_replace('/\s+/', ' ', $in[$k])) === 0;
        $res = ['status' => 'ok', 'address' => $out, 'changed' => ! ($same('address1') && $same('address2') && $same('city') && $same('state') && $same('zip')),
            'note' => $dpv === 'D' ? 'USPS confirmed the building; add the apartment or suite number if there is one.'
                : ($dpv === 'S' ? 'USPS did not confirm the apartment or suite number: check it.' : ''),
            'message' => ''];
        Cache::put($key, $res, now()->addDays(30));

        return $res;
    }

    /** The access token, cached encrypted until shortly before it expires. */
    private static function token(): ?string
    {
        try {
            if ($t = Cache::get(self::TOKEN_KEY)) {
                return Crypt::decryptString($t);
            }
        } catch (Throwable) {
            Cache::forget(self::TOKEN_KEY);
        }
        try {
            $r = Http::timeout(15)->asJson()->acceptJson()->post(rtrim((string) config('services.usps.base_url'), '/').'/oauth2/v3/token', [
                'grant_type' => 'client_credentials', 'client_id' => config('services.usps.key'),
                'client_secret' => config('services.usps.secret'), 'scope' => 'addresses',
            ]);
        } catch (Throwable $e) {
            self::$lastError = 'sign-in, no answer: '.mb_substr($e->getMessage(), 0, 200);
            Log::warning('USPS address: '.self::$lastError);

            return null;
        }
        $t = (string) ($r->json('access_token') ?? '');
        if (! $r->successful() || $t === '') {
            self::$lastError = 'sign-in refused, HTTP '.$r->status();
            Log::warning('USPS address: '.self::$lastError);

            return null;
        }
        Cache::put(self::TOKEN_KEY, Crypt::encryptString($t), now()->addSeconds(max(60, (int) ($r->json('expires_in') ?? 3600) - 300)));

        return $t;
    }

    /** The Test button: sign in and check a well-known address (USPS headquarters). Not cached. */
    public static function test(): array
    {
        if (! config('services.usps.key') || ! config('services.usps.secret')) {
            return ['tone' => 'bad', 'title' => 'Keys missing', 'detail' => 'Enter the consumer key and secret.'];
        }
        if (! config('services.usps.enabled', true)) {
            return ['tone' => 'neutral', 'title' => 'Switched off', 'detail' => 'Address checks are off (Settings below): addresses are kept as typed.'];
        }
        Cache::forget(self::TOKEN_KEY);
        self::$lastError = '';
        if (self::token() === null) {
            return ['tone' => 'bad', 'title' => 'Sign-in refused', 'detail' => 'Check the consumer key and secret ('.self::$lastError.').'];
        }
        $probe = ['address1' => '475 Lenfant Plaza SW', 'city' => 'Washington', 'state' => 'DC', 'zip' => '20260'];
        Cache::forget('usps:addr:'.md5(strtoupper((string) json_encode($probe + ['address2' => '']))));
        $r = self::check($probe);
        if ($r['status'] === 'ok') {
            $a = $r['address'];

            return ['tone' => 'ok', 'title' => 'Address checks work', 'detail' => "Signed in; test address: {$a['address1']}, {$a['city']} {$a['state']} {$a['zip']}-{$a['zip4']}."];
        }
        $licence = str_starts_with(self::$lastError, 'HTTP 403');

        return ['tone' => 'warn', 'title' => $licence ? 'Signed in, licence not approved yet' : 'Signed in, address check refused',
            'detail' => ($licence ? 'USPS refuses address checks until the Addresses API Licence is approved (cop.usps.com > My Account > API Licenses). Until then addresses are kept as typed. ' : '')
                .(self::$lastError !== '' ? 'USPS: '.self::$lastError : '')];
    }
}

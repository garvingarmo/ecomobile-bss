<?php

namespace App\Integrations;

use App\Models\Carrier;
use App\Models\Line;
use App\Models\Sim;
use App\Suppliers\Outcome;
use App\Suppliers\SupplierResult;
use App\Suppliers\Suppliers;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * The Test button on each integration (owner, Dec 6 2026). Every test is read-only: a lookup, a token request or a
 * key check; nothing is changed anywhere. The answer never contains a key or token. The last result is kept 30 days.
 */
final class IntegrationTester
{
    /** Integrations tested in the browser (the Maps key only works from bss.ecomobile.com pages). */
    public const IN_BROWSER = ['google_maps'];

    public static function testable(string $key): bool
    {
        return in_array($key, ['pwg', '321', 'apex', 'telispire', 'usps', 'turnstile', 'google_maps'], true);
    }

    /** @return array{tone: string, title: string, detail: string} */
    public function run(string $key): array
    {
        try {
            return match ($key) {
                'pwg', '321' => $this->carrier($key),
                'apex' => $this->apex(),
                'telispire' => $this->telispire(),
                'usps' => \App\Addresses\Usps::test(),
                'turnstile' => $this->turnstile(),
                default => ['tone' => 'neutral', 'title' => 'No test', 'detail' => 'This integration has no test.'],
            };
        } catch (Throwable $e) {
            return ['tone' => 'bad', 'title' => 'Test could not run', 'detail' => mb_substr($e->getMessage(), 0, 300)];
        }
    }

    public static function remember(string $key, array $result, string $by): void
    {
        Cache::put("integration-test:{$key}", $result + ['at' => now()->toIso8601String(), 'by' => $by], now()->addDays(30));
    }

    public static function last(string $key): ?array
    {
        return Cache::get("integration-test:{$key}");
    }

    /** A carrier lookup: a BSS line on that carrier (line inquiry), else a SIM of its inventory (SIM check). */
    private function carrier(string $code): array
    {
        if (config("suppliers.{$code}.driver") !== 'live') {
            return ['tone' => 'neutral', 'title' => 'Test answers: no call made', 'detail' => 'Connection is set to test answers. Set it to Live to test the real connection.'];
        }
        $missing = collect(Integrations::get($code)['secrets'])->filter(fn ($d) => (string) config($d[0]) === '')->map(fn ($d) => $d[1])->values();
        if ($missing->isNotEmpty()) {
            return ['tone' => 'bad', 'title' => 'Keys missing', 'detail' => 'Not set: '.$missing->join(', ').'.'];
        }
        $supplier = (new Suppliers)->get($code);
        $carrierId = Carrier::where('code', $code)->value('id');
        $line = $carrierId ? Line::where('carrier_id', $carrierId)->whereNotNull('msisdn')->latest('id')->first() : null;
        if ($line) {
            $what = 'Line lookup on '.$line->msisdn;
            $subject = 'line';
            $r = $supplier->lineInquiry($line->msisdn);
        } else {
            $iccid = Sim::where('supplier', $code)->latest('id')->value('iccid');
            $what = $iccid ? 'SIM check on '.substr($iccid, 0, 6).'…'.substr($iccid, -4) : 'SIM check on a made-up SIM number';
            $subject = $iccid ? 'SIM' : 'made-up SIM';
            $r = $supplier->querySim($iccid ?: '8901260000000000000');
        }

        return $this->fromResult($r, $what, $subject);
    }

    private function fromResult(SupplierResult $r, string $what, string $subject): array
    {
        if ($r->ok()) {
            $status = $r->get('status');

            return ['tone' => 'ok', 'title' => 'Connected', 'detail' => $what.': answered'.($status ? " (status {$status})" : '').'. Keys accepted.'];
        }
        if ($r->outcome === Outcome::Unknown) {
            return ['tone' => 'bad', 'title' => 'No answer', 'detail' => $what.': '.trim(($r->errorCode ?? '').' '.($r->errorMessage ?? '')).'. The carrier could not be reached (address, network or certificate).'];
        }
        $msg = trim(($r->errorCode ? "error {$r->errorCode}: " : '').($r->errorMessage ?? ''));
        $login = preg_match('/auth|login|credential|token|password|clec|invalid user|not authori[sz]ed/i', $msg);

        return $login
            ? ['tone' => 'bad', 'title' => 'Keys refused', 'detail' => $what.': '.$msg]
            : ['tone' => 'warn', 'title' => 'Connected, lookup refused', 'detail' => $what.': '.$msg.'. The carrier answered, so the address and keys work; the refusal is about the '.$subject.'.'];
    }

    /** APEX: ask the token service for a token with the client ID and secret (works without the VPN). */
    private function apex(): array
    {
        $c = config('suppliers.apex');
        $missing = collect(['client_id' => 'Client ID', 'client_secret' => 'Client secret', 'scope' => 'Scope'])->filter(fn ($l, $k) => (string) ($c[$k] ?? '') === '');
        if ($missing->isNotEmpty()) {
            return ['tone' => 'bad', 'title' => 'Keys missing', 'detail' => 'Not set: '.$missing->join(', ').'.'];
        }
        $r = Http::asForm()->timeout(15)->post($c['token_url'], [
            'grant_type' => 'client_credentials', 'client_id' => $c['client_id'], 'client_secret' => $c['client_secret'], 'scope' => $c['scope'],
        ]);
        if ($r->successful() && $r->json('access_token')) {
            return ['tone' => 'ok', 'title' => 'Token received', 'detail' => 'The token service accepted the client ID and secret (token valid '.(int) $r->json('expires_in').' seconds; not kept). Calls to AT&T also need the VPN.'];
        }

        return ['tone' => 'bad', 'title' => 'Token refused', 'detail' => 'HTTP '.$r->status().': '.mb_substr((string) ($r->json('error_description') ?? $r->json('error') ?? 'no detail'), 0, 300)];
    }

    /** Telispire: the sign-in check (ValidateUser). Read-only; works before the connection is set to Live. */
    private function telispire(): array
    {
        $c = config('suppliers.telispire');
        $missing = collect(['username' => 'Username', 'password' => 'Password'])->filter(fn ($l, $k) => (string) ($c[$k] ?? '') === '');
        if ($missing->isNotEmpty()) {
            return ['tone' => 'bad', 'title' => 'Keys missing', 'detail' => 'Not set: '.$missing->join(', ').'.'];
        }
        try {
            $r = (new \App\Suppliers\Telispire\Client($c))->call('ValidateUser');
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            return ['tone' => 'bad', 'title' => 'No answer', 'detail' => 'Telispire could not be reached: '.mb_substr($e->getMessage(), 0, 200)];
        }
        if ($r['fault'] !== null) {
            $login = preg_match('/invalid|password|user|credential|authori[sz]|denied|login/i', $r['fault']);

            return ['tone' => 'bad', 'title' => $login ? 'Sign-in refused' : 'Telispire refused the check', 'detail' => 'HTTP '.$r['http'].': '.$r['fault']];
        }
        $answer = (string) ($r['values']['ValidateUserResult'] ?? '');
        if ($r['http'] !== 200 || preg_match('/invalid|fail|false|denied|error|locked|expired/i', $answer)) {
            return ['tone' => 'bad', 'title' => 'Sign-in refused', 'detail' => 'HTTP '.$r['http'].'. Telispire answered: '.($answer !== '' ? mb_substr($answer, 0, 200) : '(nothing)')];
        }

        return ['tone' => 'ok', 'title' => 'Signed in', 'detail' => 'Telispire accepted the username and password'.($answer !== '' ? ' (answer: '.mb_substr($answer, 0, 120).')' : '').'.'
            .(config('suppliers.telispire.driver') !== 'live' ? ' Line requests are not built yet.' : '')];
    }

    /** Turnstile: send a dummy answer with the secret; Cloudflare says whether the secret is valid. */
    private function turnstile(): array
    {
        $secret = (string) config('services.turnstile.secret_key');
        $site = (string) config('services.turnstile.site_key');
        if ($secret === '') {
            return ['tone' => 'bad', 'title' => 'Keys missing', 'detail' => 'Not set: Secret key.'];
        }
        $r = Http::asForm()->timeout(10)->post('https://challenges.cloudflare.com/turnstile/v0/siteverify', ['secret' => $secret, 'response' => 'bss-integration-test']);
        $codes = (array) $r->json('error-codes', []);
        if (in_array('invalid-input-secret', $codes, true) || in_array('missing-input-secret', $codes, true)) {
            return ['tone' => 'bad', 'title' => 'Secret key refused', 'detail' => 'Cloudflare does not know this secret key. Copy it again from the widget.'];
        }
        if (! $r->successful() && $codes === []) {
            return ['tone' => 'bad', 'title' => 'No answer', 'detail' => 'Cloudflare answered HTTP '.$r->status().'.'];
        }

        return $site === ''
            ? ['tone' => 'warn', 'title' => 'Secret key accepted, site key missing', 'detail' => 'Enter the site key: the sign-in check is off until both are set.']
            : ['tone' => 'ok', 'title' => 'Secret key accepted', 'detail' => 'Cloudflare accepted the secret key. The site key is checked on the sign-in page: sign out and in to see it work.'];
    }
}

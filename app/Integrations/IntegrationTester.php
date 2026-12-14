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
        return Integrations::get($key) !== null;   // every integration has a test (owner, Dec 10 2026)
    }

    /** @return array{tone: string, title: string, detail: string} */
    public function run(string $key): array
    {
        try {
            return match ($key) {
                'pwg', '321' => $this->carrier($key),
                'apex' => $this->apex(),
                'telispire' => $this->telispire(),
                'telgoo5' => $this->telgoo5(),
                'usps' => \App\Addresses\Usps::test(),
                'turnstile' => $this->turnstile(),
                'networkip' => $this->networkip(),
                'stripe' => app(\App\Payments\Stripe::class)->test(),
                'payflow' => app(\App\Payments\Payflow::class)->test(),
                'twilio' => app(\App\Sms\Twilio::class)->test(),
                'sendgrid' => \App\Mail\MailSetup::test(),
                'bc' => $this->blueconnects(),
                'api_clients' => $this->apiClients(),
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
            $v = (new \App\Suppliers\Telispire\Client($c))->validate();
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            return ['tone' => 'bad', 'title' => 'No answer', 'detail' => 'Telispire could not be reached: '.mb_substr($e->getMessage(), 0, 200)];
        }

        return ['tone' => $v['ok'] ? 'ok' : 'bad', 'title' => $v['title'],
            'detail' => $v['detail'].($v['ok'] && config('suppliers.telispire.driver') !== 'live' ? ' Line requests are not built yet.' : '')];
    }

    /** Telgoo5: the log-in (authenticate) only; nothing is changed. */
    private function telgoo5(): array
    {
        $t = app(\App\Telgoo5\Client::class)->test();

        return ['tone' => $t['ok'] ? 'ok' : 'bad', 'title' => $t['ok'] ? 'Log-in accepted' : 'Log-in failed',
            'detail' => $t['message'].($t['ok'] && ! config('services.telgoo5.enabled') ? ' The bridge is off: turn it on below when ready.' : '')];
    }

    /**
     * NetworkIP: the PIN registered to a line's number (findPinByRegisteredPhoneNumber, read-only). The number: a line in
     * service on a NetworkIP carrier, BSS-run first, else run by Telgoo5.
     */
    private function networkip(): array
    {
        $nip = app(\App\Ild\NetworkIp::class);
        if (! $nip->configured()) {
            return ['tone' => 'bad', 'title' => 'Keys missing', 'detail' => 'Set the username, check key and customer ID.'];
        }
        $line = Line::whereNotNull('msisdn')->whereIn('status', ['active', 'suspended', 'hotlined'])
            ->whereIn('carrier_id', Carrier::whereIn('code', (array) config('services.networkip.carriers', ['pwg']))->pluck('id'))
            ->orderByRaw("managed_by = 'telgoo5'")->orderByDesc('id')->first();
        if ($line === null) {
            return ['tone' => 'neutral', 'title' => 'No line to look up', 'detail' => 'No PWG line in service with a number yet.'];
        }
        $r = $nip->lookup((string) $line->msisdn);
        $fault = (string) ($r['data']['faultCode'] ?? '');
        if ($r['pin']) {
            return ['tone' => 'ok', 'title' => 'Connected', 'detail' => 'NetworkIP answered for line …'.substr((string) $line->msisdn, -4).': account found ('.($r['data']['pinStatus'] ?? 'status not given').').'];
        }
        if ($fault === '7001') {
            return ['tone' => 'bad', 'title' => 'Not allowed', 'detail' => 'NetworkIP accepts this login but does not let it look accounts up (7001 Permission denied). Ask NetworkIP to grant the login the permission pnrGetPinDetail; for the BSS to manage lines it also needs apiBlackFriday (createAccount), pnrAddVirtualPin (add number), pnrDelVirtualPin (remove number) and apiReqAcctReload (reloads).'];
        }
        if (in_array($fault, ['2000', '7012', '7018'], true)) {
            return ['tone' => 'bad', 'title' => 'Not allowed', 'detail' => 'NetworkIP: '.$r['message'].'.'];
        }
        if ($fault !== '' && ! str_starts_with($r['message'], 'HTTP')) {
            return ['tone' => 'ok', 'title' => 'Connected', 'detail' => 'NetworkIP answered for line …'.substr((string) $line->msisdn, -4).': no account on that number, with or without the leading 1 (NetworkIP: '.$r['message'].', fault '.$fault.').'];
        }

        return ['tone' => 'bad', 'title' => 'Refused', 'detail' => 'NetworkIP: '.$r['message'].(str_contains($r['message'], '403') ? '. This server\'s address (allow-list) or the keys.' : '.')];
    }

    /** BlueConnects (AT&T) has no direct connection yet: its lines are reached through Telgoo5, so the test asks Telgoo5 for one. */
    private function blueconnects(): array
    {
        $line = Line::whereNotNull('msisdn')->whereIn('status', ['active', 'suspended'])->whereIn('carrier_id', Carrier::where('code', 'bc')->pluck('id'))->orderByDesc('id')->first();
        if ($line === null) {
            return ['tone' => 'neutral', 'title' => 'No line to look up', 'detail' => 'No AT&T (BlueConnects) line in service in the BSS yet.'];
        }
        if (! app(\App\Telgoo5\Bridge::class)->on()) {
            return ['tone' => 'neutral', 'title' => 'Through Telgoo5', 'detail' => 'AT&T lines are reached through Telgoo5, and the Telgoo5 bridge is off.'];
        }
        $d = app(\App\Telgoo5\Bridge::class)->info(['mdn' => (string) $line->msisdn]);

        return $d !== null ? ['tone' => 'ok', 'title' => 'Reached through Telgoo5', 'detail' => 'Telgoo5 answered for AT&T line …'.substr((string) $line->msisdn, -4).' (status '.($d['status'] ?? '?').'). No direct connection from the BSS yet.']
            : ['tone' => 'bad', 'title' => 'Not found', 'detail' => 'Telgoo5 has no record for AT&T line …'.substr((string) $line->msisdn, -4).'.'];
    }

    /** API clients: which are switched on, and when each last called the BSS API. */
    private function apiClients(): array
    {
        $clients = \App\Models\Channel::orderBy('name')->get();
        if ($clients->isEmpty()) {
            return ['tone' => 'bad', 'title' => 'No clients', 'detail' => 'No system can call the BSS API yet.'];
        }
        $on = $clients->where('active', true);
        $detail = $clients->map(fn ($c) => $c->name.': '.($c->active ? 'on' : 'off').', last call '.($c->last_used_at ? \Illuminate\Support\Carbon::parse($c->last_used_at)->diffForHumans() : 'never'))->implode('; ');

        return ['tone' => $on->isNotEmpty() ? 'ok' : 'bad', 'title' => $on->count().' of '.$clients->count().' switched on', 'detail' => $detail.'.'];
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

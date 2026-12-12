<?php

namespace App\Telgoo5;

use App\Models\SupplierCall;
use App\Suppliers\CallLog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Telgoo5 REST API, as the dealer portal calls it (portal App\Services\Telgoo5\Client and App\Support\Telgoo5Token):
 * - log-in with vendor_id, username, password, pin (Settings > Integrations > Telgoo5); every answer carries the next
 *   token, single-use and valid about 15 seconds (kept 10);
 * - agent_id, token_id and source API are added to every request;
 * - ONE call at a time (owner's rule: tokens are single use, calls never run in parallel), no fixed pauses: the next call
 *   goes as soon as the previous one answered;
 * - ICCIDs come as JSON numbers too big for PHP integers: decoded as text;
 * - every call is kept in supplier_calls (supplier telgoo5), masked, with the full answer encrypted.
 */
class Client
{
    private const TOKEN_KEY = 'telgoo5:next-token';

    private const QUEUE_LOCK = 'telgoo5:queue';

    /** Requests sent in the last minute (times) per Telgoo5 endpoint and action, across the whole BSS: each kept under 50 a minute. */
    private const RATE_KEY = 'telgoo5:sent:';

    /** Waits for the rate limit (replaced in tests). @var (callable(float): void)|null */
    public static $sleep = null;

    /** Keys masked in the call log on top of CallLog's own list (Telgoo5's field names). */
    private const MASK = '/password|pin$|^pin|ssn|dob|qr_code|activation_code|first_name|last_name|name_on_card|email|address|account_number|card_number|cvv|expiration|expiry/i';

    public function enabled(): bool
    {
        return (bool) config('services.telgoo5.enabled');
    }

    /** @return list<string> the log-in fields still missing */
    public function missing(): array
    {
        $c = (array) config('services.telgoo5');
        $labels = ['vendor_id' => 'Vendor ID', 'username' => 'Username', 'password' => 'Password', 'pin' => 'PIN', 'agent_id' => 'Agent ID'];

        return array_values(array_filter($labels, fn ($l, $k) => trim((string) ($c[$k] ?? '')) === '', ARRAY_FILTER_USE_BOTH));
    }

    /** $wait: how long to wait for the calls ahead of this one (a page waits a few seconds; a job up to two minutes). */
    public function call(string $path, array $payload, ?int $timeout = null, bool $stateChanging = false, int $wait = 120): Result
    {
        if ($this->missing()) {
            return Result::failure('Telgoo5 keys are not set (Settings > Integrations > Telgoo5).');
        }
        $payload += ['agent_id' => (string) config('services.telgoo5.agent_id'), 'token_id' => self::tokenId(), 'source' => 'API'];
        try {
            // one at a time: a caller waits for the previous call's answer (it holds the next token)
            return Cache::lock(self::QUEUE_LOCK, 180)->block($wait, fn () => $this->send($path, $payload, $timeout ?? (int) config('services.telgoo5.timeout', 50), $stateChanging));
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
            return Result::failure('Telgoo5 is busy with other requests. Please try again in a minute.');
        }
    }

    /** The log-in alone (Integrations Test button). @return array{ok: bool, message: string} */
    public function test(): array
    {
        // the log-in needs only these four (Telgoo5 authenticate); the Agent ID is needed from the first real call
        if ($m = array_values(array_diff($this->missing(), ['Agent ID']))) {
            return ['ok' => false, 'message' => 'Not set: '.implode(', ', $m).'.'];
        }
        try {
            return Cache::lock(self::QUEUE_LOCK, 60)->block(30, function () {
                Cache::forget(self::TOKEN_KEY);
                [$token, $why] = $this->authenticate();

                return $token !== null ? ['ok' => true, 'message' => 'Telgoo5 accepted the log-in (authenticate) and gave a token.'
                    .(in_array('Agent ID', $this->missing(), true) ? ' Still to set before the bridge can work: Agent ID.' : '')] : ['ok' => false, 'message' => 'Log-in refused: '.$why];
            });
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
            return ['ok' => false, 'message' => 'Telgoo5 is busy with other requests. Try again in a minute.'];
        }
    }

    /**
     * Telgoo5 raises an alarm above 50 requests a minute to the same endpoint and action (owner, Dec 9 2026): a request
     * waits until fewer than services.telgoo5.per_minute (45) of the same endpoint + action (log-ins counted as their own)
     * were sent in the last 60 seconds. Runs inside the queue lock, so the count is exact across every page, API call and
     * command. No wait while under the limit.
     */
    public static function pace(string $path, string $action = ''): void
    {
        $limit = max(1, min(50, (int) config('services.telgoo5.per_minute', 45)));
        $key = self::RATE_KEY.trim($path, '/').':'.$action;
        $now = microtime(true);
        $sent = array_values(array_filter((array) Cache::get($key, []), fn ($t) => $t > $now - 60));
        if (count($sent) >= $limit) {
            $wait = $sent[count($sent) - $limit] + 60 - $now + 0.05;
            if ($wait > 0) {
                Log::info('telgoo5: '.$limit.' requests to '.$path.' '.$action.' in the last minute; waiting '.round($wait, 1).' s');
                (self::$sleep ?? fn (float $s) => usleep((int) ($s * 1_000_000)))($wait);
                $now += $wait;
            }
        }
        $sent[] = $now;
        Cache::put($key, array_slice($sent, -60), 120);
    }

    /** Not a Telgoo5 field (its log-in takes vendor ID, username, password, PIN): the dealer portal adds its user's ID; 1 when not set, as the portal's website check does. */
    private static function tokenId(): string
    {
        return trim((string) config('services.telgoo5.token_id')) ?: '1';
    }

    private function send(string $path, array $payload, int $timeout, bool $stateChanging): Result
    {
        $token = Cache::pull(self::TOKEN_KEY);
        if (! is_string($token) || $token === '') {
            [$token, $why] = $this->authenticate();
            if ($token === null) {
                return $this->logged($path, $payload, Result::failure('Could not log in to Telgoo5: '.$why), 0, $stateChanging);
            }
        }
        self::pace($path, (string) ($payload['action'] ?? ''));
        $start = microtime(true);
        try {
            $response = Http::withHeaders(['token' => $token, 'Content-Type' => 'application/json'])->timeout($timeout)
                ->post(rtrim((string) config('services.telgoo5.base_url'), '/').$path, $payload);
        } catch (Throwable $e) {
            Log::warning('telgoo5 call failed: '.$e->getMessage());

            return $this->logged($path, $payload, Result::failure('No answer from Telgoo5 ('.mb_substr($e->getMessage(), 0, 120).').'), $start, $stateChanging);
        }
        $data = json_decode((string) $response->body(), true, 512, JSON_BIGINT_AS_STRING);
        $result = new Result($response->status(), is_array($data) ? $data : []);
        // keep the next token from a good answer; anything else: no token is kept (a used or stale one is never handed out)
        $next = $result->ok() ? ($data['token'] ?? null) : null;
        if (is_string($next) && $next !== '') {
            Cache::put(self::TOKEN_KEY, $next, 10);
        }

        return $this->logged($path, $payload, $result, $start, $stateChanging);
    }

    /** @return array{0: ?string, 1: string} [token, why not] */
    private function authenticate(): array
    {
        $c = (array) config('services.telgoo5');
        self::pace('/authenticate');
        try {
            $r = Http::withHeaders(['Content-Type' => 'application/json'])->timeout(30)->post(rtrim((string) $c['base_url'], '/').'/authenticate', [
                'vendor_id' => (string) $c['vendor_id'], 'username' => (string) $c['username'], 'password' => (string) $c['password'],
                'pin' => (string) $c['pin'], 'token_id' => self::tokenId(),
            ]);
        } catch (Throwable $e) {
            return [null, 'no answer ('.mb_substr($e->getMessage(), 0, 120).')'];
        }
        $token = $r->successful() ? $r->json('token') : null;
        if (is_string($token) && $token !== '') {
            return [$token, ''];
        }
        $why = implode(' ', Result::flatten($r->json('errors') ?? [])) ?: (string) ($r->json('msg') ?? '');

        return [null, ($why !== '' ? $why : 'HTTP '.$r->status()).' (check the keys)'];
    }

    private function logged(string $path, array $payload, Result $r, float|int $start, bool $stateChanging): Result
    {
        try {
            $hide = function (array $a) use (&$hide): array {
                foreach ($a as $k => $v) {
                    if (is_array($v)) {
                        $a[$k] = $hide($v);
                    } elseif (is_string($k) && $v !== null && $v !== '' && preg_match(self::MASK, $k)) {
                        $a[$k] = '***';
                    }
                }

                return $a;
            };
            $answer = $r->localError === null ? $r->data : null;
            unset($answer['token']);
            $tx = mb_substr((string) ($payload['external_transaction_id'] ?? ''), 0, 56) ?: 't5-'.\Illuminate\Support\Str::uuid();
            if (SupplierCall::where('transaction_id', $tx)->exists()) {
                $tx .= '-'.\Illuminate\Support\Str::lower(\Illuminate\Support\Str::random(6));   // the same request sent again
            }
            SupplierCall::create([
                'supplier' => 'telgoo5', 'operation' => mb_substr((string) ($payload['action'] ?? trim($path, '/')), 0, 60),
                'transaction_id' => $tx, 'state_changing' => $stateChanging,
                'http_status' => $r->status ?: null,
                'outcome' => $r->ok() ? 'success' : ($r->noAnswer() ? 'unknown' : 'failed'),
                'error_code' => $r->ok() ? null : (mb_substr((string) ($r->data['msg_code'] ?? ''), 0, 40) ?: null),
                'error_message' => $r->ok() ? null : mb_substr($r->message(), 0, 500),
                'request' => CallLog::mask($hide($payload)), 'response' => $answer === null ? null : CallLog::mask($hide($answer)),
                'response_full' => $answer, 'duration_ms' => $start ? (int) round((microtime(true) - $start) * 1000) : 0,
            ]);
        } catch (Throwable $e) {
            Log::warning('telgoo5 call log not written: '.$e->getMessage());
        }

        return $r;
    }
}

<?php

namespace App\Suppliers\Pwg;

use App\Suppliers\CallLog;
use App\Suppliers\Outcome;
use App\Suppliers\SupplierResult;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use SimpleXMLElement;

/**
 * HTTP client for PWG's XML API (PWG API doc 10/23/2023): one URL, POST, the request type in <request type="...">.
 *
 * - The session (CLEC id, username, token, PIN) is added here and never logged.
 * - PWG has no transaction-id header: each call still gets our own ID, kept in the call log.
 * - <response status="failure"> with <errors><error><code>/<message> is a refusal; status="success" is done, with any
 *   <warning> kept as a warning.
 * - State-changing calls are sent once (a timeout is Outcome::Unknown); queries are retried (config query_retries).
 * - PWG accepts requests only from the server's registered IP, and allows 8 transactions a second per MVNO for all
 *   callers together (portal, Telgoo5 and the BSS).
 * - PWG numbers each request itself; when two requests on our PWG account (portal, Telgoo5 and the BSS share it) get
 *   the same number, PWG refuses one with "Transaction ID can not be duplicate" and does nothing with it. That refusal
 *   is sent again after a short wait (DUPLICATE_RESENDS times), for changes too: nothing was done.
 */
class Client
{
    private const NS = 'http://www.oss.vcarecorporation.com/oss';

    public const DUPLICATE_RESENDS = 3;

    /** How the client waits before a resend, in seconds (tests replace it so they never wait). @var (callable(float): void)|null */
    public static $sleep = null;

    /** @param  array<string, mixed>  $config  config('suppliers.pwg') */
    public function __construct(private readonly array $config) {}

    /** @param  array<string, string|null>  $fields */
    public function query(string $type, array $fields): SupplierResult
    {
        $tries = 1 + max(0, (int) ($this->config['query_retries'] ?? 0));
        $result = null;
        for ($i = 0; $i < $tries; $i++) {
            $result = $this->send($type, $fields, false);
            if (! $result->unknown()) {
                break;
            }
        }

        return $result;
    }

    /** @param  array<string, string|null>  $fields */
    public function change(string $type, array $fields): SupplierResult
    {
        return $this->send($type, $fields, true);
    }

    /** @param  array<string, string|array|null>  $fields  an array value is a block of tags (e.g. E911ADDRESS) */
    public function xml(string $type, array $fields): string
    {
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $tags = function (array $fields) use (&$tags, $e): string {
            $out = '';
            foreach ($fields as $tag => $value) {
                $out .= "<{$tag}>".(is_array($value) ? $tags($value) : $e($value ?? ''))."</{$tag}>";
            }

            return $out;
        };
        $body = $tags($fields);

        return '<?xml version="1.0" encoding="utf-8"?>'
            .'<wholeSaleApi xmlns="'.self::NS.'" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            .'<session><clec><id>'.$e($this->config['clec_id']).'</id><agentUser>'
            .'<username>'.$e($this->config['username']).'</username>'
            .'<token>'.$e($this->config['token']).'</token>'
            .'<pin>'.$e($this->config['pin']).'</pin>'
            .'</agentUser></clec></session>'
            .'<request type="'.$e($type).'">'.$body.'</request></wholeSaleApi>';
    }

    /** PWG's refusal of a request whose transaction number clashed with another one: PWG did nothing with it. */
    public static function duplicateRefusal(SupplierResult $r): bool
    {
        return $r->outcome === Outcome::Failed && preg_match('/transaction\s*id\s*can\s*not\s*be\s*duplicate/i', (string) $r->errorMessage) === 1;
    }

    /** @param  array<string, string|null>  $fields */
    private function send(string $type, array $fields, bool $stateChanging): SupplierResult
    {
        $result = $this->sendOnce($type, $fields, $stateChanging);
        for ($i = 1; $i <= self::DUPLICATE_RESENDS && self::duplicateRefusal($result); $i++) {
            $wait = 1.1 + random_int(0, 400) / 1000;
            self::$sleep ? (self::$sleep)($wait) : usleep((int) ($wait * 1_000_000));
            $result = $this->sendOnce($type, $fields, $stateChanging);
        }

        return $result;
    }

    /** @param  array<string, string|null>  $fields */
    private function sendOnce(string $type, array $fields, bool $stateChanging): SupplierResult
    {
        foreach (['clec_id', 'username', 'token', 'pin'] as $key) {
            if (empty($this->config[$key])) {
                throw new RuntimeException("PWG: {$key} is not set.");
            }
        }

        $transactionId = (string) Str::uuid();
        $timeout = $stateChanging ? ($this->config['timeout'] ?? 60) : ($this->config['query_timeout'] ?? 20);
        $started = hrtime(true);
        $httpStatus = null;
        $parsed = null;

        try {
            $response = Http::withBody($this->xml($type, $fields), 'text/xml')
                ->withOptions([
                    // PWG's certificate on its API port does not verify (owner accepted, Dec 3 2026: PWG only accepts
                    // the server's registered IP). Switch on with SUPPLIER_PWG_VERIFY_TLS=true if PWG fixes it.
                    'verify' => (bool) ($this->config['verify_tls'] ?? false),
                ])
                ->connectTimeout(10)
                ->timeout($timeout)
                ->post($this->config['base_url']);

            $httpStatus = $response->status();
            $parsed = self::toArray($response->body());
            $result = $this->classify($transactionId, $httpStatus, $parsed);
        } catch (ConnectionException) {
            $result = new SupplierResult(Outcome::Unknown, $transactionId, errorCode: 'NO_ANSWER',
                errorMessage: 'No answer from PWG (timeout or connection failure).');
        }

        CallLog::write('pwg', $type, $transactionId, $stateChanging, $fields, $httpStatus, $parsed, $result,
            (int) ((hrtime(true) - $started) / 1_000_000));

        return $result;
    }

    /**
     * The <response> element as an array (tags as keys; repeated tags become lists), with its attributes under
     * "@attributes". Null when the body is not PWG XML.
     *
     * @return array<string, mixed>|null
     */
    public static function toArray(string $body): ?array
    {
        if (trim($body) === '') {
            return null;
        }

        $previous = libxml_use_internal_errors(true);
        // Drop the default namespace so elements can be read by name.
        $xml = simplexml_load_string(preg_replace('/\sxmlns="[^"]*"/', '', $body, 1) ?? '', SimpleXMLElement::class, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if ($xml === false || ! isset($xml->response)) {
            return null;
        }

        $array = json_decode((string) json_encode($xml->response), true);

        return is_array($array) ? $array : null;
    }

    /** @param  array<string, mixed>|null  $response */
    public function classify(string $transactionId, int $httpStatus, ?array $response): SupplierResult
    {
        if ($httpStatus >= 500) {
            return new SupplierResult(Outcome::Unknown, $transactionId, errorCode: "HTTP_{$httpStatus}", errorMessage: 'PWG gateway error.');
        }
        if ($httpStatus >= 300) {
            return new SupplierResult(Outcome::Failed, $transactionId, errorCode: "HTTP_{$httpStatus}", errorMessage: 'PWG refused the request.');
        }
        if ($response === null) {
            return new SupplierResult(Outcome::Unknown, $transactionId, errorCode: 'BAD_ANSWER', errorMessage: 'PWG answered without a readable response.');
        }

        $status = strtolower((string) ($response['@attributes']['status'] ?? ''));

        if ($status === 'failure') {
            $errors = $response['errors']['error'] ?? [];
            $first = isset($errors['code']) || isset($errors['message']) ? $errors : ($errors[0] ?? []);

            return new SupplierResult(Outcome::Failed, $transactionId, $response,
                errorCode: self::text($first['code'] ?? 'FAILURE'), errorMessage: self::text($first['message'] ?? ''));
        }

        if ($status !== 'success') {
            return new SupplierResult(Outcome::Unknown, $transactionId, $response, errorCode: 'BAD_ANSWER',
                errorMessage: 'PWG answered without a success or failure status.');
        }

        $warnings = array_values(array_filter(array_map([self::class, 'text'], (array) ($response['warning'] ?? []))));

        return new SupplierResult($warnings ? Outcome::Warning : Outcome::Success, $transactionId, $response, $warnings);
    }

    /** An element's text; empty elements come back from json_encode as []. */
    public static function text(mixed $value): string
    {
        return is_array($value) ? '' : trim((string) $value);
    }
}

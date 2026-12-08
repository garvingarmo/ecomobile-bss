<?php

namespace App\Suppliers\Telispire;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Telispire MdnServices (Verizon network, docs/telispire-api.md): SOAP 1.1, one URL, username and password in every
 * request body. Used so far: the sign-in check (Integrations Test button) and the monthly password change
 * (membership.asmx ChangePassword, TelispirePassword). Line operations come once Telispire answers the study's questions.
 */
final class Client
{
    public const NS = 'urn:telispire:MdnServices';

    public const MEMBERSHIP_NS = 'http://tempuri.org/';

    public function __construct(private readonly array $config) {}

    /**
     * Calls one operation and returns its answer elements (name => text) and a SOAP fault, if any.
     *
     * @param  array<string, string|int|bool|null>  $fields
     * @return array{http: int, fault: ?string, values: array<string, string>}
     */
    public function call(string $operation, array $fields = [], string $ns = self::NS, ?string $url = null): array
    {
        foreach (['username', 'password'] as $key) {
            if ((string) ($this->config[$key] ?? '') === '') {
                throw new RuntimeException("Telispire: {$key} is not set.");
            }
        }
        $response = Http::withHeaders(['SOAPAction' => '"'.rtrim($ns, '/').'/'.$operation.'"'])
            ->withBody($this->envelope($operation, $fields, $ns), 'text/xml; charset=utf-8')
            ->timeout((int) ($this->config['query_timeout'] ?? 20))
            ->post($url ?? (string) $this->config['base_url']);

        return ['http' => $response->status()] + self::parse($response->body(), $operation, $ns);
    }

    /**
     * The sign-in check (ValidateUser, read-only).
     *
     * @return array{ok: bool, title: string, detail: string}
     */
    public function validate(): array
    {
        $r = $this->call('ValidateUser');
        if ($r['fault'] !== null) {
            return ['ok' => false, 'title' => preg_match('/invalid|password|user|credential|authori[sz]|denied|login|locked/i', $r['fault']) ? 'Sign-in refused' : 'Telispire refused the check',
                'detail' => 'HTTP '.$r['http'].': '.$r['fault']];
        }
        $answer = (string) ($r['values']['ValidateUserResult'] ?? '');
        if ($r['http'] !== 200 || preg_match('/invalid|fail|false|denied|error|locked|expired/i', $answer)) {
            return ['ok' => false, 'title' => 'Sign-in refused', 'detail' => 'HTTP '.$r['http'].'. Telispire answered: '.($answer !== '' ? mb_substr($answer, 0, 200) : '(nothing)')];
        }

        return ['ok' => true, 'title' => 'Signed in', 'detail' => 'Telispire accepted the username and password'.($answer !== '' ? ' (answer: '.mb_substr($answer, 0, 120).')' : '').'.'];
    }

    /**
     * Membership ChangePassword (membership.asmx, owner Dec 8 2026: the password must change every 30 days or the
     * user is locked out).
     *
     * @return array{http: int, fault: ?string, hasError: bool, message: string, expires: ?string}
     */
    public function changePassword(string $newPassword): array
    {
        $url = (string) ($this->config['membership_url'] ?? '') ?: str_replace('mdnservices.asmx', 'membership.asmx', (string) $this->config['base_url']);
        $r = $this->call('ChangePassword', ['newPassword' => $newPassword], self::MEMBERSHIP_NS, $url);
        $v = $r['values'];

        return ['http' => $r['http'], 'fault' => $r['fault'],
            'hasError' => $r['fault'] !== null || $r['http'] !== 200 || ! array_key_exists('hasError', $v) || strtolower($v['hasError']) !== 'false',
            'message' => mb_substr((string) ($v['errorMessage'] ?? ''), 0, 300), 'expires' => ($v['passwordExpires'] ?? '') ?: null];
    }

    public function envelope(string $operation, array $fields, string $ns = self::NS): string
    {
        $e = fn ($v) => htmlspecialchars(is_bool($v) ? ($v ? 'true' : 'false') : (string) $v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $body = '<username>'.$e($this->config['username']).'</username><password>'.$e($this->config['password']).'</password>';
        foreach ($fields as $name => $value) {
            $body .= "<{$name}>".$e($value)."</{$name}>";
        }

        return '<?xml version="1.0" encoding="utf-8"?>'
            .'<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
            .'<'.$operation.' xmlns="'.$ns.'">'.$body.'</'.$operation.'>'
            .'</soap:Body></soap:Envelope>';
    }

    /** @return array{fault: ?string, values: array<string, string>} */
    public static function parse(string $xml, string $operation, string $ns = self::NS): array
    {
        $old = libxml_use_internal_errors(true);
        $doc = simplexml_load_string($xml, options: LIBXML_NONET);
        libxml_use_internal_errors($old);
        if ($doc === false) {
            return ['fault' => 'Not an XML answer.', 'values' => []];
        }
        $doc->registerXPathNamespace('soap', 'http://schemas.xmlsoap.org/soap/envelope/');
        $fault = $doc->xpath('//soap:Fault/faultstring');
        if ($fault) {
            return ['fault' => mb_substr(trim((string) $fault[0]), 0, 300), 'values' => []];
        }
        $doc->registerXPathNamespace('t', $ns);
        $values = [];
        foreach ($doc->xpath('//t:'.$operation.'Response/*') ?: [] as $node) {
            $values[$node->getName()] = trim((string) $node);
        }

        return ['fault' => null, 'values' => $values];
    }
}

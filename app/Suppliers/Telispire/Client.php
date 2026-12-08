<?php

namespace App\Suppliers\Telispire;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Telispire MdnServices (Verizon network, docs/telispire-api.md): SOAP 1.1, one URL, username and password in every
 * request body. Only the read-only sign-in check is used so far (the Integrations Test button); the line operations
 * come once Telispire answers the questions in the study.
 */
final class Client
{
    public const NS = 'urn:telispire:MdnServices';

    public function __construct(private readonly array $config) {}

    /**
     * Calls one operation and returns its answer elements (name => text) and a SOAP fault, if any.
     *
     * @param  array<string, string|int|bool|null>  $fields
     * @return array{http: int, fault: ?string, values: array<string, string>}
     */
    public function call(string $operation, array $fields = []): array
    {
        foreach (['username', 'password'] as $key) {
            if ((string) ($this->config[$key] ?? '') === '') {
                throw new RuntimeException("Telispire: {$key} is not set.");
            }
        }
        $response = Http::withHeaders(['SOAPAction' => '"'.self::NS.'/'.$operation.'"'])
            ->withBody($this->envelope($operation, $fields), 'text/xml; charset=utf-8')
            ->timeout((int) ($this->config['query_timeout'] ?? 20))
            ->post((string) $this->config['base_url']);

        return ['http' => $response->status()] + self::parse($response->body(), $operation);
    }

    public function envelope(string $operation, array $fields): string
    {
        $e = fn ($v) => htmlspecialchars(is_bool($v) ? ($v ? 'true' : 'false') : (string) $v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $body = '<username>'.$e($this->config['username']).'</username><password>'.$e($this->config['password']).'</password>';
        foreach ($fields as $name => $value) {
            $body .= "<{$name}>".$e($value)."</{$name}>";
        }

        return '<?xml version="1.0" encoding="utf-8"?>'
            .'<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
            .'<'.$operation.' xmlns="'.self::NS.'">'.$body.'</'.$operation.'>'
            .'</soap:Body></soap:Envelope>';
    }

    /** @return array{fault: ?string, values: array<string, string>} */
    public static function parse(string $xml, string $operation): array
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
        $doc->registerXPathNamespace('t', self::NS);
        $values = [];
        foreach ($doc->xpath('//t:'.$operation.'Response/*') ?: [] as $node) {
            $values[$node->getName()] = trim((string) $node);
        }

        return ['fault' => null, 'values' => $values];
    }
}

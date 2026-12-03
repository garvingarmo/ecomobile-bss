<?php

namespace App\Suppliers\ThreeTwoOne;

use App\Suppliers\CallLog;
use App\Suppliers\Outcome;
use App\Suppliers\SupplierResult;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * HTTP client for 321's API v1 (POST /api/tmo/v1/<Endpoint>, JSON).
 *
 * - Every request gets a unique transaction-id, logged with the masked request and answer.
 * - HTTP 200 can still be a failure: data.error and every result[].status are checked.
 * - State-changing calls are sent once: a timeout or gateway failure is Outcome::Unknown, never retried here.
 *   Queries are retried (config query_retries) with a new transaction-id each time.
 */
class Client
{
    private const PATH = '/api/tmo/v1/';

    /** @param  array<string, mixed>  $config  config('suppliers.321') */
    public function __construct(private readonly array $config) {}

    /** @param  array<string, mixed>  $body */
    public function query(string $endpoint, array $body): SupplierResult
    {
        $tries = 1 + max(0, (int) ($this->config['query_retries'] ?? 0));
        $result = null;

        for ($i = 0; $i < $tries; $i++) {
            $result = $this->send($endpoint, $body, false);
            if (! $result->unknown()) {
                break;
            }
        }

        return $result;
    }

    /** @param  array<string, mixed>  $body */
    public function change(string $endpoint, array $body): SupplierResult
    {
        return $this->send($endpoint, $body, true);
    }

    /** @param  array<string, mixed>  $body */
    private function send(string $endpoint, array $body, bool $stateChanging): SupplierResult
    {
        if (empty($this->config['client_id']) || empty($this->config['api_key'])) {
            throw new RuntimeException('321: client id or API key is not set.');
        }

        $transactionId = (string) Str::uuid();
        $timeout = $stateChanging ? ($this->config['timeout'] ?? 60) : ($this->config['query_timeout'] ?? 20);
        $started = hrtime(true);
        $httpStatus = null;
        $json = null;

        try {
            $response = Http::withHeaders([
                'client-id' => (string) $this->config['client_id'],
                'client-api-key' => (string) $this->config['api_key'],
                'transaction-id' => $transactionId,
            ])
                ->acceptJson()
                ->asJson()
                ->timeout($timeout)
                ->post(rtrim($this->config['base_url'], '/').self::PATH.$endpoint, $body);

            $httpStatus = $response->status();
            $decoded = $response->json();
            $json = is_array($decoded) ? $decoded : null;
            $result = $this->classify($transactionId, $httpStatus, $json);
        } catch (ConnectionException $e) {
            $result = new SupplierResult(Outcome::Unknown, $transactionId, errorCode: 'NO_ANSWER',
                errorMessage: 'No answer from 321 (timeout or connection failure).');
        }

        CallLog::write('321', $endpoint, $transactionId, $stateChanging, $body, $httpStatus, $json, $result,
            (int) ((hrtime(true) - $started) / 1_000_000));

        return $result;
    }

    /** @param  array<string, mixed>|null  $json */
    public function classify(string $transactionId, int $httpStatus, ?array $json): SupplierResult
    {
        if ($httpStatus >= 500) {
            return new SupplierResult(Outcome::Unknown, $transactionId, errorCode: "HTTP_{$httpStatus}",
                errorMessage: '321 gateway error.');
        }
        if ($httpStatus >= 300) {
            return new SupplierResult(Outcome::Failed, $transactionId, errorCode: "HTTP_{$httpStatus}",
                errorMessage: (string) ($json['message'] ?? $json['title'] ?? '321 refused the request.'));
        }
        if ($json === null) {
            return new SupplierResult(Outcome::Unknown, $transactionId, errorCode: 'BAD_ANSWER',
                errorMessage: '321 answered without JSON.');
        }

        // Most answers wrap the payload in "data"; some (AdjustBalance) do not.
        $payload = isset($json['data']) && is_array($json['data']) ? $json['data'] : $json;

        $error = $payload['error'] ?? null;
        if (is_array($error) && array_filter($error, fn ($v) => $v !== null && $v !== '' && $v !== 0) !== []) {
            return new SupplierResult(Outcome::Failed, $transactionId, $payload,
                errorCode: (string) ($error['code'] ?? $error['error'] ?? 'ERROR'),
                errorMessage: (string) ($error['message'] ?? ''));
        }

        $warnings = [];
        foreach ((array) ($payload['result'] ?? []) as $row) {
            $status = strtoupper((string) ($row['status'] ?? ''));
            if ($status === 'ERROR') {
                return new SupplierResult(Outcome::Failed, $transactionId, $payload,
                    errorCode: (string) ($row['result'] ?? 'ERROR'), errorMessage: '321 returned an error result.');
            }
            if ($status === 'WARNING') {
                $warnings[] = (string) ($row['result'] ?? 'WARNING');
            }
        }

        return new SupplierResult($warnings ? Outcome::Warning : Outcome::Success, $transactionId, $payload, $warnings);
    }
}

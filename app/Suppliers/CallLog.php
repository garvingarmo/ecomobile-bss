<?php

namespace App\Suppliers;

use App\Models\SupplierCall;

/**
 * Writes every aggregator call to `supplier_calls`: the request masked (it never contains our login), the answer
 * masked in `response` and in full, encrypted, in `response_full` (owner, Dec 3 2026: keep all information returned).
 */
final class CallLog
{
    /** Fields whose value is replaced entirely. */
    private const HIDE = [
        'e911addressstreet1', 'e911addressstreet2', 'e911addresscity', 'street', 'street1', 'street2', 'address',
        'firstname', 'lastname', 'name', 'email', 'pin', 'password', 'accountnumber', 'ssn', 'token',
        'puk', 'puk1', 'puk2', 'pin1', 'pin2', 'ki', 'opc',
        'activationcode', 'matchingid',   // an eSIM's QR content: whoever has it can install the eSIM
    ];

    /** Fields that keep their last 4 characters. */
    private const LAST4 = ['msisdn', 'mdn', 'iccid', 'sim', 'esn', 'imei', 'eid', 'accountid'];

    /**
     * @param  array<string, mixed>  $request
     * @param  array<string, mixed>|null  $response
     */
    public static function write(
        string $supplier,
        string $operation,
        string $transactionId,
        bool $stateChanging,
        array $request,
        ?int $httpStatus,
        ?array $response,
        SupplierResult $result,
        int $durationMs,
    ): void {
        SupplierCall::create([
            'supplier' => $supplier,
            'operation' => $operation,
            'transaction_id' => $transactionId,
            'state_changing' => $stateChanging,
            'http_status' => $httpStatus,
            'outcome' => $result->outcome->value,
            'error_code' => $result->errorCode,
            'error_message' => $result->errorMessage !== null ? mb_substr($result->errorMessage, 0, 500) : null,
            'request' => self::mask($request),
            'response' => $response === null ? null : self::mask($response),
            'response_full' => $response,
            'duration_ms' => $durationMs,
        ]);
    }

    /**
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    public static function mask(array $data): array
    {
        foreach ($data as $key => $value) {
            $k = is_string($key) ? strtolower(str_replace(['_', '-'], '', $key)) : '';

            if (is_array($value)) {
                $data[$key] = self::mask($value);
            } elseif ($value === null || $value === '') {
                continue;
            } elseif (in_array($k, self::HIDE, true)) {
                $data[$key] = '***';
            } elseif (in_array($k, self::LAST4, true)) {
                $s = (string) $value;
                $data[$key] = strlen($s) > 4 ? str_repeat('*', strlen($s) - 4).substr($s, -4) : '****';
            }
        }

        return $data;
    }
}

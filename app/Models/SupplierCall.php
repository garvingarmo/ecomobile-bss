<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One call to an aggregator: kept for support (quote the transaction_id), reconciliation and audit.
 * `response` is masked; `response_full` is everything the aggregator returned, encrypted with APP_KEY.
 */
class SupplierCall extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'supplier', 'operation', 'transaction_id', 'state_changing', 'http_status', 'outcome',
        'error_code', 'error_message', 'request', 'response', 'response_full', 'duration_ms',
    ];

    /** The full, unmasked answer is only read on purpose (support, disputes), never in lists or JSON. */
    protected $hidden = ['response_full'];

    protected function casts(): array
    {
        return [
            'state_changing' => 'boolean',
            'request' => 'array',
            'response' => 'array',
            'response_full' => 'encrypted:array',
        ];
    }
}

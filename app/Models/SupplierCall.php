<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One call to an aggregator: kept for support (quote the transaction_id), reconciliation and audit. */
class SupplierCall extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'supplier', 'operation', 'transaction_id', 'state_changing', 'http_status', 'outcome',
        'error_code', 'error_message', 'request', 'response', 'duration_ms',
    ];

    protected function casts(): array
    {
        return [
            'state_changing' => 'boolean',
            'request' => 'array',
            'response' => 'array',
        ];
    }
}

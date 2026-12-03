<?php

/*
| Aggregators (MVNAs). Keys and passwords come from Google Secret Manager through the environment; never put a value
| here or in git. "driver" is "fake" (answers like the aggregator without calling it) or "live".
*/

return [

    '321' => [
        'driver' => env('SUPPLIER_321_DRIVER', 'fake'),
        'base_url' => env('SUPPLIER_321_BASE_URL', 'https://prodapitmo.321communications.com'),
        'client_id' => env('SUPPLIER_321_CLIENT_ID'),
        'api_key' => env('SUPPLIER_321_API_KEY'),
        'timeout' => (int) env('SUPPLIER_321_TIMEOUT', 60),         // seconds, state-changing calls
        'query_timeout' => (int) env('SUPPLIER_321_QUERY_TIMEOUT', 20),
        'query_retries' => (int) env('SUPPLIER_321_QUERY_RETRIES', 1), // queries only; changes are never retried
    ],

];

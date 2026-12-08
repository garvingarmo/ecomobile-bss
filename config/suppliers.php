<?php

/*
| Aggregators (MVNAs). Keys and passwords come from Google Secret Manager through the environment; never put a value
| here or in git. "driver" is "fake" (answers like the aggregator without calling it) or "live".
|
| "network" is what dealers and customers see (tmo = T-Mobile, att = AT&T).
| "handled_by" says who activates this aggregator's SIMs today: "bss" (this system) or "telgoo5" (the portal's
| existing path). The portal routes a SIM by this answer.
*/

return [

    '321' => [
        'network' => 'tmo',
        'handled_by' => 'bss',
        'driver' => env('SUPPLIER_321_DRIVER', 'fake'),
        'base_url' => env('SUPPLIER_321_BASE_URL', 'https://prodapitmo.321communications.com'),
        'client_id' => env('SUPPLIER_321_CLIENT_ID'),
        'api_key' => env('SUPPLIER_321_API_KEY'),
        'timeout' => (int) env('SUPPLIER_321_TIMEOUT', 60),         // seconds, state-changing calls
        'query_timeout' => (int) env('SUPPLIER_321_QUERY_TIMEOUT', 20),
        'query_retries' => (int) env('SUPPLIER_321_QUERY_RETRIES', 1), // queries only; changes are never retried
    ],

    // PWG: the BSS's first direct connection (decision 24). Same login as the portal's Validate SIM.
    // "handled_by" stays telgoo5 until the BSS activates PWG lines; then it becomes a setting per SIM batch.
    'pwg' => [
        'network' => 'tmo',
        'handled_by' => 'telgoo5',
        'driver' => env('SUPPLIER_PWG_DRIVER', 'fake'),
        'base_url' => env('SUPPLIER_PWG_BASE_URL', 'https://oss.vcarecorporation.com:22712/api/'),
        'clec_id' => env('SUPPLIER_PWG_CLEC_ID'),
        'username' => env('SUPPLIER_PWG_USERNAME'),
        'token' => env('SUPPLIER_PWG_TOKEN'),
        'pin' => env('SUPPLIER_PWG_PIN'),
        'verify_tls' => (bool) env('SUPPLIER_PWG_VERIFY_TLS', false),
        'timeout' => (int) env('SUPPLIER_PWG_TIMEOUT', 60),
        'query_timeout' => (int) env('SUPPLIER_PWG_QUERY_TIMEOUT', 15),
        'query_retries' => (int) env('SUPPLIER_PWG_QUERY_RETRIES', 1),
    ],

    // Inventory and routing only for now; its lines stay on Telgoo5.

    'bc' => [
        'network' => 'att',
        'handled_by' => 'telgoo5',
        'driver' => 'fake',
    ],

    // AT&T APEX (decision 43, docs/apex-api.md): direct with AT&T over a VPN; JWT bearer token from Microsoft's token
    // service. Fake until AT&T gives VPN access and UAT credentials. Values only in the server's .env.
    'apex' => [
        'network' => 'att',
        'handled_by' => 'bss',
        'driver' => env('SUPPLIER_APEX_DRIVER', 'fake'),
        'environment' => env('SUPPLIER_APEX_ENV', 'uat'),          // uat or live
        'token_url' => env('SUPPLIER_APEX_TOKEN_URL', 'https://login.microsoftonline.com/e741d71c-c6b6-47b0-803c-0f3b32b07556/oauth2/v2.0/token'),
        'client_id' => env('SUPPLIER_APEX_CLIENT_ID'),
        'client_secret' => env('SUPPLIER_APEX_CLIENT_SECRET'),
        'scope' => env('SUPPLIER_APEX_SCOPE'),
        'fan' => env('SUPPLIER_APEX_FAN'),                           // EcoMobile's foundation account number
        'timeout' => (int) env('SUPPLIER_APEX_TIMEOUT', 60),
        'query_timeout' => (int) env('SUPPLIER_APEX_QUERY_TIMEOUT', 20),
        'query_retries' => (int) env('SUPPLIER_APEX_QUERY_RETRIES', 1),
    ],

    // Telispire (docs/telispire-api.md): aggregator on the Verizon network. SOAP, username and password in each
    // request. Onboarding: only the sign-in check (Integrations Test button) so far. Values only in .env / Integrations.
    'telispire' => [
        'network' => 'vzw',
        'handled_by' => 'bss',
        'driver' => env('SUPPLIER_TELISPIRE_DRIVER', 'fake'),
        'base_url' => env('SUPPLIER_TELISPIRE_BASE_URL', 'https://wirelessprovisioning.com/desktopmodules/telispire.webservices/mdnservices.asmx'),
        'username' => env('SUPPLIER_TELISPIRE_USERNAME'),
        'password' => env('SUPPLIER_TELISPIRE_PASSWORD'),
        'timeout' => (int) env('SUPPLIER_TELISPIRE_TIMEOUT', 60),
        'query_timeout' => (int) env('SUPPLIER_TELISPIRE_QUERY_TIMEOUT', 20),
        'query_retries' => (int) env('SUPPLIER_TELISPIRE_QUERY_RETRIES', 1),
    ],

];

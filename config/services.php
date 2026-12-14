<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Address search on the customer form (Google Places, as in the dealer portal). Key restricted to the BSS site.
    'google_maps' => [
        'key' => env('GOOGLE_MAPS_API_KEY'),
    ],

    // USPS Addresses API v3 (owner, Dec 8 2026): customer and E911 addresses in USPS form. Keys in Settings >
    // Integrations (encrypted) or .env. Licence pending: answers "unavailable" and addresses stay as typed.
    'usps' => [
        'key' => env('USPS_CONSUMER_KEY'),
        'secret' => env('USPS_CONSUMER_SECRET'),
        'enabled' => (bool) env('USPS_ENABLED', true),
        'base_url' => env('USPS_BASE_URL', 'https://apis.usps.com'),
    ],

    // Cloudflare Turnstile on the staff sign-in (security standard, section 5). The site key is public; the secret
    // stays in .env. The widget must allow the hostname bss.ecomobile.com.
    'turnstile' => [
        'site_key' => env('TURNSTILE_SITE_KEY'),
        'secret_key' => env('TURNSTILE_SECRET_KEY'),
    ],

    // NetworkIP (owner, Dec 9 2026): international calling (ILD) for PWG lines; each PWG activation needs a NetworkIP
    // account. Telgoo5 creates them today for the lines it activates; the BSS will once it creates PWG lines itself or
    // takes customers over. Keys in Settings > Integrations > NetworkIP. Not called until its API is built (docs pending).
    // Fields as the dealer portal's old NetworkIP connection had them (removed Nov 24 2026; dealerportal branch
    // archive/before-cleanup-2026-11, ILDController): SOAP at /mobileopild, requests signed with an md5 check value.
    // Payment gateways (owner, Dec 12 2026): cards are kept as gateway tokens, never as numbers. Stripe for accounts the
    // BSS runs; Payflow Pro (EcoMobile's own account, the one Telgoo5 charges through). Keys in Settings > Integrations.
    'stripe' => [
        'secret_key' => env('STRIPE_SECRET_KEY'),
        'publishable_key' => env('STRIPE_PUBLISHABLE_KEY'),
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
        'enabled' => (bool) env('STRIPE_ENABLED', false),
        'timeout' => (int) env('STRIPE_TIMEOUT', 30),
    ],
    'payflow' => [
        'mode' => env('PAYFLOW_MODE', 'test'),   // test: pilot-payflowpro.paypal.com; live: payflowpro.paypal.com
        'partner' => env('PAYFLOW_PARTNER', 'PayPal'),
        'vendor' => env('PAYFLOW_VENDOR'),
        'user' => env('PAYFLOW_USER'),
        'password' => env('PAYFLOW_PASSWORD'),
        'enabled' => (bool) env('PAYFLOW_ENABLED', false),
        'timeout' => (int) env('PAYFLOW_TIMEOUT', 45),
    ],

    // Email to customers (owner, Dec 14 2026): SendGrid, as the dealer portal. From address and name are entered in
    // Settings > Integrations > SendGrid (no addresses in code). redirect_to: every email goes there instead (testing).
    'sendgrid' => [
        'api_key' => env('SENDGRID_API_KEY'),
        'enabled' => (bool) env('SENDGRID_ENABLED', false),
        'redirect_to' => env('MAIL_REDIRECT_TO'),
    ],

    // SMS to customers (owner, Dec 14 2026): Twilio; PWG lines may later go through PWG's own SMS request (spec pending).
    'twilio' => [
        'account_sid' => env('TWILIO_ACCOUNT_SID'),
        'auth_token' => env('TWILIO_AUTH_TOKEN'),
        'from' => env('TWILIO_FROM'),                                   // +1… number, or empty with a Messaging Service
        'messaging_service_sid' => env('TWILIO_MESSAGING_SERVICE_SID'), // MG…
        'enabled' => (bool) env('TWILIO_ENABLED', false),
        'timeout' => (int) env('TWILIO_TIMEOUT', 20),
    ],

    'networkip' => [
        'base_url' => env('NETWORKIP_BASE_URL', 'https://api.networkip.net/mobileopild'),
        'username' => env('NETWORKIP_USERNAME'),
        'check_key' => env('NETWORKIP_CHECK_KEY'),
        'customer' => env('NETWORKIP_CUSTOMER'),
        'sub_customer' => env('NETWORKIP_SUB_CUSTOMER'),
        'enabled' => (bool) env('NETWORKIP_ENABLED', false),
        'carriers' => ['pwg'],   // the BSS keeps a PIN for every line it runs on these carriers
        // requestAccountReload transaction code per international calling top-up kind (empty = not available yet)
        'trans_code_unlimited' => env('NETWORKIP_TRANS_CODE_UNLIMITED', 'UILD'),
        'trans_code_paygo' => env('NETWORKIP_TRANS_CODE_PAYGO', 'RILD'),   // Telgoo5's ILDTOPUP list, Dec 9 2026
        'trans_code_promo' => env('NETWORKIP_TRANS_CODE_PROMO', 'PILD'),
    ],

    // Telgoo5 bridge (owner, Dec 8 2026; docs/telgoo5-bridge.md): customers still run by Telgoo5 are looked up and topped up
    // through Telgoo5's REST API, the same calls the dealer portal makes. Keys in Settings > Integrations > Telgoo5
    // (encrypted) or .env. Off until the keys are in and the owner turns it on. Staff-only: never named to dealers.
    'telgoo5' => [
        'enabled' => (bool) env('TELGOO5_ENABLED', false),
        'base_url' => env('TELGOO5_BASE_URL', 'https://www.vcareapi.com:8080'),
        'vendor_id' => env('TELGOO5_VENDOR_ID'),
        'username' => env('TELGOO5_USERNAME'),
        'password' => env('TELGOO5_PASSWORD'),
        'pin' => env('TELGOO5_PIN'),
        'agent_id' => env('TELGOO5_AGENT_ID'),
        'token_id' => env('TELGOO5_TOKEN_ID'),
        'timeout' => (int) env('TELGOO5_TIMEOUT', 50),
        // Telgoo5 raises an alarm above 50 requests a minute to one endpoint + action (owner, Dec 9 2026): each waits to stay at or under this
        'per_minute' => (int) env('TELGOO5_PER_MINUTE', 45),
        // the disconnection reason (Telgoo5 PC448) sent when staff cancel a line
        'cancel_issue_id' => env('TELGOO5_CANCEL_ISSUE_ID', ''),
        // new activations of carriers "Activated by Telgoo5" go through Telgoo5 (needs the bridge on too)
        'activations' => (bool) env('TELGOO5_ACTIVATIONS', false),
        // a free top-up (payment skipped, given by staff) is sent to Telgoo5's add_topup with this payment method
        'free_topup_method' => env('TELGOO5_FREE_TOPUP_METHOD', 'OTHER_PAYMENT_OPTION'),
        // the new SIM's model in Telgoo5 for a SIM change (empty = the line's current model), as the portal's setting
        'sim_swap_model_id' => env('TELGOO5_SIM_SWAP_MODEL_ID', ''),
        // the BSS carrier -> Telgoo5's carrier code, and whether Telgoo5 sets Wi-Fi Calling on it (as the dealer portal)
        'carriers' => [
            'pwg' => ['code' => 'TMB', 'wifi_calling' => true],
            'bc' => ['code' => 'BLUECONNECTSATT', 'wifi_calling' => false],
        ],
    ],

];

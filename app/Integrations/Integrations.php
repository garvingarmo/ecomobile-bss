<?php

namespace App\Integrations;

use App\Models\Integration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The integrations the BSS uses (Settings → Integrations, owner Dec 6 2026). Each has its own page. Keys can be entered
 * on the page (owner, Dec 6 2026: no server login): stored encrypted with APP_KEY, never shown again, saving one needs
 * the authenticator code. A key entered on the page overrides .env; removing it falls back to .env. Plain settings
 * override .env the same way (empty = as in .env). Every change is logged with a reason, never with a key's value.
 */
final class Integrations
{
    public const CACHE_KEY = 'integrations.overrides';

    /** Information fields kept for every integration. Never passwords or keys. */
    public const INFO = [
        'account' => ['Account / reference', 'text'],
        'support_name' => ['Support contact', 'text'],
        'support_email' => ['Support email', 'email'],
        'support_phone' => ['Support phone', 'text'],
        'portal_url' => ['Their portal', 'url'],
        'notes' => ['Notes', 'textarea'],
    ];

    /**
     * key => name, kind, used_for, carrier (code, for carriers), secrets (ENV => [config path, label]),
     * plain (field => [config path, label, type, ENV, choices|null, help]).
     */
    public static function all(): array
    {
        $timeouts = fn (string $c, string $e) => [
            'timeout' => ["suppliers.{$c}.timeout", 'Change timeout (seconds)', 'int', "SUPPLIER_{$e}_TIMEOUT", null, 'How long a change waits for an answer.'],
            'query_timeout' => ["suppliers.{$c}.query_timeout", 'Lookup timeout (seconds)', 'int', "SUPPLIER_{$e}_QUERY_TIMEOUT", null, null],
        ];
        $driver = fn (string $c, string $e) => ["suppliers.{$c}.driver", 'Connection', 'choice', "SUPPLIER_{$e}_DRIVER",
            ['fake' => 'Test answers (no calls)', 'live' => 'Live'], 'Test answers never reach the carrier. In production a live carrier refuses test answers.'];

        return [
            'pwg' => [
                'name' => 'PWG', 'kind' => 'Carrier', 'carrier' => 'pwg',
                'used_for' => 'T-Mobile lines: SIM check, activation, plans, suspension, Wi-Fi Calling (XML API).',
                'secrets' => ['SUPPLIER_PWG_CLEC_ID' => ['suppliers.pwg.clec_id', 'CLEC ID'], 'SUPPLIER_PWG_USERNAME' => ['suppliers.pwg.username', 'Username'],
                    'SUPPLIER_PWG_TOKEN' => ['suppliers.pwg.token', 'Token'], 'SUPPLIER_PWG_PIN' => ['suppliers.pwg.pin', 'PIN']],
                'plain' => ['driver' => $driver('pwg', 'PWG'),
                    'base_url' => ['suppliers.pwg.base_url', 'API address', 'url', 'SUPPLIER_PWG_BASE_URL', null, null],
                    'verify_tls' => ['suppliers.pwg.verify_tls', 'Check the certificate', 'bool', 'SUPPLIER_PWG_VERIFY_TLS', null,
                        "Off today: PWG's certificate does not verify (accepted Dec 3 2026). Turn on once PWG fixes it."]] + $timeouts('pwg', 'PWG'),
            ],
            '321' => [
                'name' => '321 Communications', 'kind' => 'Carrier', 'carrier' => '321',
                'used_for' => 'T-Mobile lines (JSON API). Onboarding.',
                'secrets' => ['SUPPLIER_321_CLIENT_ID' => ['suppliers.321.client_id', 'Client ID'], 'SUPPLIER_321_API_KEY' => ['suppliers.321.api_key', 'API key']],
                'plain' => ['driver' => $driver('321', '321'),
                    'base_url' => ['suppliers.321.base_url', 'API address', 'url', 'SUPPLIER_321_BASE_URL', null, null]] + $timeouts('321', '321'),
            ],
            'apex' => [
                'name' => 'AT&T APEX', 'kind' => 'Carrier', 'carrier' => 'apex',
                'used_for' => 'AT&T lines, direct with AT&T (JSON APIs over a VPN). Onboarding: docs/apex-api.md.',
                'secrets' => ['SUPPLIER_APEX_CLIENT_ID' => ['suppliers.apex.client_id', 'Client ID'], 'SUPPLIER_APEX_CLIENT_SECRET' => ['suppliers.apex.client_secret', 'Client secret'],
                    'SUPPLIER_APEX_SCOPE' => ['suppliers.apex.scope', 'Scope']],
                'plain' => ['driver' => $driver('apex', 'APEX'),
                    'environment' => ['suppliers.apex.environment', 'Environment', 'choice', 'SUPPLIER_APEX_ENV', ['uat' => 'UAT (test)', 'live' => 'Production'], null],
                    'fan' => ['suppliers.apex.fan', 'Foundation account number (FAN)', 'digits8', 'SUPPLIER_APEX_FAN', null, "EcoMobile's AT&T foundation account, 8 digits."],
                    'token_url' => ['suppliers.apex.token_url', 'Token address', 'url', 'SUPPLIER_APEX_TOKEN_URL', null, null]] + $timeouts('apex', 'APEX'),
            ],
            'telispire' => [
                'name' => 'Telispire', 'kind' => 'Carrier', 'carrier' => 'telispire',
                'used_for' => 'Verizon lines (SOAP web service). Onboarding: docs/telispire-api.md.',
                'secrets' => ['SUPPLIER_TELISPIRE_USERNAME' => ['suppliers.telispire.username', 'Username'], 'SUPPLIER_TELISPIRE_PASSWORD' => ['suppliers.telispire.password', 'Password']],
                'plain' => ['driver' => $driver('telispire', 'TELISPIRE'),
                    'base_url' => ['suppliers.telispire.base_url', 'API address', 'url', 'SUPPLIER_TELISPIRE_BASE_URL', null, null]] + $timeouts('telispire', 'TELISPIRE'),
            ],
            'telgoo5' => [
                'name' => 'Telgoo5', 'kind' => 'Current activation system',
                'used_for' => 'The bridge (docs/telgoo5-bridge.md): customers still run by Telgoo5 are looked up, topped up and their port-ins fixed or cancelled through it, with the same calls the dealer portal makes. One call at a time. Staff-only: never named to dealers.',
                'secrets' => ['TELGOO5_VENDOR_ID' => ['services.telgoo5.vendor_id', 'Vendor ID'], 'TELGOO5_USERNAME' => ['services.telgoo5.username', 'Username'],
                    'TELGOO5_PASSWORD' => ['services.telgoo5.password', 'Password'], 'TELGOO5_PIN' => ['services.telgoo5.pin', 'PIN']],
                'plain' => [
                    'enabled' => ['services.telgoo5.enabled', 'Bridge', 'bool', 'TELGOO5_ENABLED', null, 'On: the BSS API answers for Telgoo5 customers through Telgoo5. Off: only BSS lines are answered.'],
                    'base_url' => ['services.telgoo5.base_url', 'API address', 'url', 'TELGOO5_BASE_URL', null, null],
                    'agent_id' => ['services.telgoo5.agent_id', 'Agent ID (API user login)', 'text', 'TELGOO5_AGENT_ID', null, 'Required. The Telgoo5 API user login, the same as TELGOO5_AGENT_ID in the dealer portal\'s settings.'],
                    'token_id' => ['services.telgoo5.token_id', 'API user ID (token_id, optional)', 'text', 'TELGOO5_TOKEN_ID', null, 'Not needed by Telgoo5: the dealer portal sends its own user ID here. Empty = 1.'],
                    'activations' => ['services.telgoo5.activations', 'New activations through Telgoo5', 'bool', 'TELGOO5_ACTIVATIONS', null, 'On: new lines of carriers "Activated by Telgoo5" (Carriers page) are created through Telgoo5, as the dealer portal does today. Each BSS plan needs its Telgoo5 plan code (Plans).'],
                    'free_topup_method' => ['services.telgoo5.free_topup_method', 'Free top-up payment method', 'choice', 'TELGOO5_FREE_TOPUP_METHOD',
                        ['OTHER_PAYMENT_OPTION' => 'OTHER_PAYMENT_OPTION', 'CASH' => 'CASH'], 'What a free top-up (payment skipped) is sent as. Paid top-ups are sent as CASH (the money is taken before), as the dealer portal does.'],
                    'sim_swap_model_id' => ['services.telgoo5.sim_swap_model_id', 'SIM change: model ID of the new SIM', 'text', 'TELGOO5_SIM_SWAP_MODEL_ID', null, 'Empty: the line\'s current model (as the dealer portal\'s sim_swap_model_id setting).'],
                    'cancel_issue_id' => ['services.telgoo5.cancel_issue_id', 'Cancel line: disconnection reason ID', 'text', 'TELGOO5_CANCEL_ISSUE_ID', null, 'Telgoo5 > Settings > Other Settings > Disconnection Reason (PC448). Needed for Cancel line on a line run by Telgoo5.'],
                    'per_minute' => ['services.telgoo5.per_minute', 'Requests per minute, per endpoint and action (at most)', 'int', 'TELGOO5_PER_MINUTE', null, 'Telgoo5 raises an alarm above 50 a minute to the same endpoint and action (e.g. customer_info). Each one is counted on its own across pages, API and commands, and waits to stay at or under this; 50 is the highest allowed.'],
                    'timeout' => ['services.telgoo5.timeout', 'Timeout (seconds)', 'int', 'TELGOO5_TIMEOUT', null, 'Calls that reach the carrier can take up to 50 seconds.'],
                ],
            ],
            'networkip' => [
                'name' => 'NetworkIP', 'kind' => 'International calling',
                'used_for' => 'International calling (ILD) for PWG lines: every PWG activation needs a NetworkIP account. Today Telgoo5 creates them for the lines it activates. The BSS will create them itself once it creates PWG lines directly or takes customers over from Telgoo5. Connection built from the dealer portal\'s old NetworkIP page (createAccount, findPinByRegisteredPhoneNumber, addRegisteredPhoneNumber, requestAccountReload); PayGo / Promo codes and removing an old number wait for NetworkIP\'s full documentation.',
                'secrets' => ['NETWORKIP_USERNAME' => ['services.networkip.username', 'Username'], 'NETWORKIP_CHECK_KEY' => ['services.networkip.check_key', 'Check key']],
                'plain' => ['base_url' => ['services.networkip.base_url', 'API address', 'url', 'NETWORKIP_BASE_URL', null, 'SOAP service (the dealer portal used /mobileopild).'],
                    'customer' => ['services.networkip.customer', 'Customer ID', 'text', 'NETWORKIP_CUSTOMER', null, null],
                    'sub_customer' => ['services.networkip.sub_customer', 'Sub-customer ID', 'text', 'NETWORKIP_SUB_CUSTOMER', null, null],
                    'enabled' => ['services.networkip.enabled', 'PINs for BSS lines', 'bool', 'NETWORKIP_ENABLED', null, 'On: every PWG line the BSS runs gets its NetworkIP PIN, linked to its number (re-linked when it changes). Lines Telgoo5 runs: Telgoo5 does it.'],
                    'trans_code_unlimited' => ['services.networkip.trans_code_unlimited', 'Unlimited ILD top-up: transaction code', 'text', 'NETWORKIP_TRANS_CODE_UNLIMITED', null, 'UILD in the old connection.'],
                    'trans_code_paygo' => ['services.networkip.trans_code_paygo', 'PayGo top-up: transaction code', 'text', 'NETWORKIP_TRANS_CODE_PAYGO', null, 'RILD (Telgoo5\'s wholesale top-up code).'],
                    'trans_code_promo' => ['services.networkip.trans_code_promo', 'Promo top-up: transaction code', 'text', 'NETWORKIP_TRANS_CODE_PROMO', null, 'PILD (Telgoo5\'s wholesale top-up code).']],
            ],
            'stripe' => [
                'name' => 'Stripe', 'kind' => 'Payments',
                'used_for' => 'Card payments for accounts the BSS runs: cards are typed into Stripe\'s own secure field and kept by Stripe; the BSS keeps only the token, brand, last 4 and expiry (never a card number or CVV). Charges, autopay and refunds use the token.',
                'secrets' => ['STRIPE_SECRET_KEY' => ['services.stripe.secret_key', 'Secret key (sk_live_… or sk_test_…)'], 'STRIPE_WEBHOOK_SECRET' => ['services.stripe.webhook_secret', 'Webhook signing secret (whsec_…)']],
                'plain' => ['publishable_key' => ['services.stripe.publishable_key', 'Publishable key (pk_…)', 'text', 'STRIPE_PUBLISHABLE_KEY', null, 'Shown in the card field on the page; not a secret.'],
                    'enabled' => ['services.stripe.enabled', 'Card payments through Stripe', 'bool', 'STRIPE_ENABLED', null, 'Off: Stripe is not used for payments (the Test still works).'],
                    'timeout' => ['services.stripe.timeout', 'Timeout (seconds)', 'int', 'STRIPE_TIMEOUT', null, null]],
            ],
            'payflow' => [
                'name' => 'Payflow Pro', 'kind' => 'Payments',
                'used_for' => 'EcoMobile\'s PayPal Payflow Pro account: the gateway Telgoo5 charges customers\' cards through. Cards are kept by Payflow; the BSS keeps the reference (PNREF), brand, last 4 and expiry, and charges again with reference transactions (never a card number or CVV).',
                'secrets' => ['PAYFLOW_PASSWORD' => ['services.payflow.password', 'API user password']],
                'plain' => ['mode' => ['services.payflow.mode', 'Mode', 'choice', 'PAYFLOW_MODE', ['test' => 'Test (pilot-payflowpro.paypal.com)', 'live' => 'Live (payflowpro.paypal.com)'], 'Test until the first real charge is checked.'],
                    'partner' => ['services.payflow.partner', 'Partner', 'text', 'PAYFLOW_PARTNER', null, 'Usually PayPal.'],
                    'vendor' => ['services.payflow.vendor', 'Vendor (merchant login)', 'text', 'PAYFLOW_VENDOR', null, null],
                    'user' => ['services.payflow.user', 'API user', 'text', 'PAYFLOW_USER', null, 'The API user made in PayPal Manager for the BSS (empty: the vendor login).'],
                    'enabled' => ['services.payflow.enabled', 'Card payments through Payflow Pro', 'bool', 'PAYFLOW_ENABLED', null, 'Off: Payflow is not used for payments (the Test still works).'],
                    'timeout' => ['services.payflow.timeout', 'Timeout (seconds)', 'int', 'PAYFLOW_TIMEOUT', null, null]],
            ],
            'sendgrid' => [
                'name' => 'SendGrid', 'kind' => 'Email',
                'used_for' => 'Email to customers of accounts the BSS runs (receipts, renewal reminders, line notices, the eSIM QR), through SendGrid as the dealer portal sends its email. The from address must be a verified sender or on an authenticated domain in SendGrid.',
                'secrets' => ['SENDGRID_API_KEY' => ['services.sendgrid.api_key', 'API key (SG.…, with Mail Send)']],
                'plain' => ['from_address' => ['mail.from.address', 'From address', 'email', 'MAIL_FROM_ADDRESS', null, 'The address customers see and reply to, on EcoMobile\'s domain.'],
                    'from_name' => ['mail.from.name', 'From name', 'text', 'MAIL_FROM_NAME', null, 'e.g. EcoMobile'],
                    'enabled' => ['services.sendgrid.enabled', 'Send email', 'bool', 'SENDGRID_ENABLED', null, 'Off: email is written to the server log, not sent.'],
                    'redirect_to' => ['services.sendgrid.redirect_to', 'Test inbox (optional)', 'email', 'MAIL_REDIRECT_TO', null, 'When set, every email goes to this address instead of the customer (testing). Empty on the live server.']],
            ],
            'twilio' => [
                'name' => 'Twilio', 'kind' => 'SMS',
                'used_for' => 'Text messages to customers of accounts the BSS runs: receipts, renewal reminders and line notices (Settings > Customer notifications). Each account\'s "Transactional SMS" setting applies; Twilio handles STOP / HELP replies.',
                'secrets' => ['TWILIO_AUTH_TOKEN' => ['services.twilio.auth_token', 'Auth token']],
                'plain' => ['account_sid' => ['services.twilio.account_sid', 'Account SID (AC…)', 'text', 'TWILIO_ACCOUNT_SID', null, 'Not a secret; the auth token is.'],
                    'from' => ['services.twilio.from', 'Sending number (+1…)', 'text', 'TWILIO_FROM', null, 'A Twilio number on the account (A2P 10DLC registered), or leave empty and use a Messaging Service.'],
                    'messaging_service_sid' => ['services.twilio.messaging_service_sid', 'Messaging Service SID (MG…, optional)', 'text', 'TWILIO_MESSAGING_SERVICE_SID', null, 'When set, messages go through the Messaging Service (its numbers and A2P registration) instead of the sending number.'],
                    'enabled' => ['services.twilio.enabled', 'Send customer SMS', 'bool', 'TWILIO_ENABLED', null, 'Off: SMS notices are written and kept as waiting (the Test still works).'],
                    'timeout' => ['services.twilio.timeout', 'Timeout (seconds)', 'int', 'TWILIO_TIMEOUT', null, null]],
            ],
            'bc' => [
                'name' => 'BlueConnects', 'kind' => 'Carrier', 'carrier' => 'bc',
                'used_for' => 'AT&T lines, reached through the current activation system today. No direct connection from the BSS yet.',
                'secrets' => [], 'plain' => [],
            ],
            'google_maps' => [
                'name' => 'Google Maps', 'kind' => 'Address search',
                'used_for' => 'Address search on the customer form (Places). The key must allow bss.ecomobile.com in Google Cloud.',
                'secrets' => ['GOOGLE_MAPS_API_KEY' => ['services.google_maps.key', 'API key']], 'plain' => [],
            ],
            'usps' => [
                'name' => 'USPS addresses', 'kind' => 'Address check',
                'used_for' => 'Puts customer and E911 addresses in USPS form (Wi-Fi Calling needs a USPS-known 911 address). Free API: 60 checks an hour, answers kept 30 days. Needs the Addresses API Licence (cop.usps.com > My Account > API Licenses); until then addresses stay as typed.',
                'secrets' => ['USPS_CONSUMER_KEY' => ['services.usps.key', 'Consumer key'], 'USPS_CONSUMER_SECRET' => ['services.usps.secret', 'Consumer secret']],
                'plain' => ['enabled' => ['services.usps.enabled', 'Address checks', 'bool', 'USPS_ENABLED', null, 'Off: addresses are kept as typed.'],
                    'base_url' => ['services.usps.base_url', 'API address', 'url', 'USPS_BASE_URL', null, null]],
            ],
            'turnstile' => [
                'name' => 'Cloudflare Turnstile', 'kind' => 'Bot check',
                'used_for' => 'Invisible check on the staff sign-in. The widget "EcoMobile BSS" must allow bss.ecomobile.com.',
                'secrets' => ['TURNSTILE_SECRET_KEY' => ['services.turnstile.secret_key', 'Secret key']],
                'plain' => ['site_key' => ['services.turnstile.site_key', 'Site key (public)', 'text', 'TURNSTILE_SITE_KEY', null, 'Shown in the page; not a secret.']],
            ],
            'api_clients' => [
                'name' => 'API clients', 'kind' => 'BSS API',
                'used_for' => 'Systems allowed to call the BSS API (dealer portal, My Account, self-activation). Each has its own signed key.',
                'secrets' => [], 'plain' => [],
            ],
        ];
    }

    public static function get(string $key): ?array
    {
        return self::all()[$key] ?? null;
    }

    /**
     * Applies the page's values over the config (.env): plain overrides, and keys entered on the page. Called once per
     * request. The cache holds plain values and the keys still encrypted (never a key in clear text).
     */
    public static function apply(): void
    {
        try {
            $saved = Cache::remember(self::CACHE_KEY, 300, function () {
                $plain = [];
                $sealed = [];
                foreach (Integration::all() as $row) {
                    foreach ((array) $row->settings as $field => $value) {
                        $def = self::all()[$row->key]['plain'][$field] ?? null;
                        if ($def !== null && $value !== null && $value !== '') {
                            $plain[$def[0]] = self::cast($def[2], $value);
                        }
                    }
                    if ($row->getRawOriginal('secrets')) {
                        $sealed[$row->key] = $row->getRawOriginal('secrets');
                    }
                }

                return ['plain' => $plain, 'sealed' => $sealed];
            });
        } catch (Throwable) {
            return;   // before the migration, or the database is down: .env as is
        }
        $config = $saved['plain'] ?? [];
        foreach ($saved['sealed'] ?? [] as $key => $cipher) {
            try {
                $values = json_decode(Crypt::decryptString($cipher), true, flags: JSON_THROW_ON_ERROR);
            } catch (Throwable) {
                Log::error('Integration keys could not be read (APP_KEY changed?): .env is used', ['integration' => $key]);

                continue;
            }
            foreach ((array) $values as $env => $value) {
                $path = self::all()[$key]['secrets'][$env][0] ?? null;
                if ($path !== null && is_string($value) && $value !== '') {
                    $config[$path] = $value;
                }
            }
        }
        if ($config) {
            config($config);
        }
    }

    /** Where a key comes from: 'page', 'env' or null (not set). */
    public static function secretSource(?Integration $row, string $env, string $path): ?string
    {
        if ($row !== null && isset(((array) $row->secrets_meta)[$env])) {
            return 'page';
        }

        return (string) config($path) !== '' ? 'env' : null;
    }

    public static function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    public static function cast(string $type, mixed $value): mixed
    {
        return match ($type) {
            'int' => (int) $value,
            'bool' => filter_var($value, FILTER_VALIDATE_BOOL),
            default => (string) $value,
        };
    }

    /** The value in .env (before any override), as text. */
    public static function envValue(string $env): ?string
    {
        $v = env($env);

        return $v === null ? null : (is_bool($v) ? ($v ? 'true' : 'false') : (string) $v);
    }

    /** Status for the list: [tone, label]. */
    public static function status(string $key): array
    {
        $i = self::all()[$key];
        $missing = collect($i['secrets'])->filter(fn ($d) => ! config($d[0]))->count();
        if (isset($i['carrier'])) {
            if ($i['plain'] === []) {
                return ['neutral', 'Not connected from the BSS'];
            }
            if (config("suppliers.{$i['carrier']}.driver") !== 'live') {
                return ['neutral', 'Test answers'];
            }

            return $missing ? ['bad', 'Keys missing'] : ['ok', 'Live connection'];
        }
        if ($key === 'api_clients') {
            $n = \App\Models\Channel::where('active', true)->count();

            return [$n ? 'ok' : 'neutral', $n.' active'];
        }
        if ($key === 'turnstile') {
            return config('services.turnstile.site_key') && ! $missing ? ['ok', 'On'] : ['warn', 'Off: keys missing'];
        }

        return $missing ? ['warn', 'Not set'] : ['ok', 'On'];
    }
}

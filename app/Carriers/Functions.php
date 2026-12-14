<?php

namespace App\Carriers;

/**
 * The BSS's standard carrier functions (docs/carrier-structure.md 2.4). Every carrier is described against this list;
 * `method` is the Supplier interface method that runs it, where it exists already.
 */
final class Functions
{
    /** key => [label, changes something?, Supplier method or null] */
    public const ALL = [
        'sim_status' => ['SIM status', false, 'querySim'],
        'device_check' => ['Device check', false, null],
        'coverage' => ['Coverage', false, null],
        'line_details' => ['Line details', false, 'lineInquiry'],
        'usage' => ['Balance / usage', false, null],
        'activate' => ['Activate', true, 'activate'],
        'esim_profile' => ['eSIM profile / QR', false, null],
        'renew_plan' => ['Buy / renew plan', true, 'purchasePlan'],
        'change_plan' => ['Change plan', true, 'changePlan'],
        'billing_code' => ['Change billing code', true, 'changeBillingCode'],
        'features' => ['Add / remove feature (SOC)', true, null],
        'adjust_balance' => ['Adjust balance', true, 'adjustBalance'],
        'suspend' => ['Suspend (hotline)', true, 'suspend'],
        'restore' => ['Restore', true, 'restore'],
        'deactivate' => ['Deactivate', true, 'deactivate'],
        'reactivate' => ['Reactivate', true, null],
        'change_sim' => ['Change SIM', true, null],
        'change_imei' => ['Change IMEI', true, null],
        'change_number' => ['Change number', true, null],
        'e911' => ['E911 / Wi-Fi Calling', true, 'updateE911'],
        'address_validation' => ['Address validation', false, null],
        'port_in' => ['Port-in', true, null],
        'port_out' => ['Port-out', true, null],
        'family_lines' => ['Family / pooled lines', true, null],
        'voicemail' => ['Voicemail', true, null],
        'sms' => ['SMS to the line', true, null],
        'network_tools' => ['Network tools', true, null],
        'plan_list' => ['Plan list', false, null],
    ];

    /** Areas, in the order the staff site lists them. */
    public const AREAS = [
        'Lookups' => ['sim_status', 'line_details', 'usage', 'device_check', 'coverage', 'address_validation', 'plan_list'],
        'Activation and ports' => ['activate', 'esim_profile', 'port_in', 'port_out'],
        'Plans and balance' => ['renew_plan', 'change_plan', 'billing_code', 'adjust_balance', 'features', 'family_lines'],
        'Line changes' => ['suspend', 'restore', 'deactivate', 'reactivate', 'change_sim', 'change_imei', 'change_number', 'e911', 'voicemail'],
        'Messages and tools' => ['sms', 'network_tools'],
    ];

    /** What each function is used for, in a few words. */
    public const USED_FOR = [
        'sim_status' => 'Is the SIM valid, free, and which carrier it belongs to (activation, SIM lookup).',
        'device_check' => 'Is the phone compatible and unlocked (IMEI), eSIM capable.',
        'coverage' => 'Is there service at the ZIP or address.',
        'line_details' => 'The line\'s status, plan, balances and features (support, sync).',
        'usage' => 'Balances and usage of the line (support, wholesale optimization).',
        'activate' => 'Turn on a new line on a SIM or eSIM with a plan.',
        'esim_profile' => 'The eSIM QR code / activation code for the customer.',
        'renew_plan' => 'Buy or renew the plan on the line (top-up, renewal).',
        'change_plan' => 'Move the line to another plan (upgrade, downgrade, suspend plan).',
        'billing_code' => 'Move the line to another billing code (wholesale rate): plan changes, the weekly review.',
        'features' => 'Add or remove a carrier feature (SOC), e.g. Wi-Fi Calling.',
        'adjust_balance' => 'Add or remove minutes, texts or data on the line.',
        'suspend' => 'Hotline the line (non-payment, lost phone).',
        'restore' => 'Remove the hotline.',
        'deactivate' => 'Disconnect the line.',
        'reactivate' => 'Reconnect a disconnected line within the reactivation window.',
        'change_sim' => 'Move the line to another SIM (lost or damaged SIM).',
        'change_imei' => 'Tell the carrier about a new phone.',
        'change_number' => 'Give the line a new phone number.',
        'e911' => 'Set the E911 address (needed for Wi-Fi Calling).',
        'address_validation' => 'Check an address before E911 or shipping.',
        'port_in' => 'Bring a customer\'s number from another carrier.',
        'port_out' => 'Answer a port-out request (number leaving).',
        'family_lines' => 'Link lines that share one balance (family, pooled).',
        'voicemail' => 'Reset the voicemail password or language.',
        'sms' => 'Send a text message to the line.',
        'network_tools' => 'Network refresh and other carrier tools.',
        'plan_list' => 'The carrier\'s plans, to keep carrier plans in sync.',
    ];

    /**
     * What is built for each carrier (code in app/Suppliers): live = proven against the carrier; written = built, not yet
     * tested with the carrier. Anything else is not built.
     */
    public const BUILT = [
        'pwg' => ['sim_status' => 'live', 'line_details' => 'live', 'activate' => 'written', 'renew_plan' => 'written',
            'change_plan' => 'written', 'billing_code' => 'written', 'suspend' => 'written', 'restore' => 'written', 'e911' => 'written', 'port_in' => 'written', 'device_check' => 'written',
            'change_sim' => 'written', 'change_number' => 'written', 'voicemail' => 'written', 'network_tools' => 'written', 'deactivate' => 'written', 'reactivate' => 'written', 'adjust_balance' => 'written', 'esim_profile' => 'written'],
        '321' => ['sim_status' => 'written', 'activate' => 'written', 'line_details' => 'written', 'suspend' => 'written',
            'restore' => 'written', 'deactivate' => 'written', 'adjust_balance' => 'written'],
    ];

    /** The request the BSS sends for a built function, where it differs from the API document's wording. */
    public const SENDS = [
        'pwg' => ['sim_status' => 'QuerySIM', 'line_details' => 'GetServiceInfo', 'activate' => 'Activate', 'renew_plan' => 'Purchase',
            'change_plan' => 'ChangePlan', 'billing_code' => 'ChangeBillingCode', 'suspend' => 'Hotline', 'restore' => 'RemoveHotline', 'e911' => 'AddWFC, UpdateE911Address',
            'port_in' => 'ValidatePort, ActivatePortin, QueryPortInStatus, ModifyPortIn, CancelPortIn', 'device_check' => 'QueryDevice',
            'change_sim' => 'SwapESN', 'change_number' => 'SwapMDN', 'voicemail' => 'ResetVoicemailPassword, ResetVoicemailLanguage',
            'network_tools' => 'QueryHLR, CancelDeviceLocation', 'deactivate' => 'Disconnect', 'reactivate' => 'Reconnect', 'adjust_balance' => 'GetServiceInfo, AdjustBalance', 'esim_profile' => 'GetESIMProfile'],
    ];

    public static function sends(string $carrier, string $key): ?string
    {
        return self::SENDS[$carrier][$key] ?? null;
    }

    public static function built(string $carrier, string $key): ?string
    {
        return self::BUILT[$carrier][$key] ?? null;
    }

    public static function label(string $key): string
    {
        return self::ALL[$key][0] ?? $key;
    }

    public static function changes(string $key): bool
    {
        return self::ALL[$key][1] ?? true;
    }

    public static function method(string $key): ?string
    {
        return self::ALL[$key][2] ?? null;
    }
}

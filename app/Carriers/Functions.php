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
        'renew_plan' => ['Buy / renew plan', true, null],
        'change_plan' => ['Change plan', true, null],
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

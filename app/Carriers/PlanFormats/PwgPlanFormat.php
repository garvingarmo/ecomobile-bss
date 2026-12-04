<?php

namespace App\Carriers\PlanFormats;

/**
 * PWG's plan set-up, as in PWG's online portal "Create plan" (owner's video, Dec 4 2026). Labels and options are PWG's.
 * "Billing rate plan" is replaced by "Billing code": the code a new line on this plan is activated on (PWG's cost is per
 * line through its billing code since Nov 12 2023; owner, Dec 4 2026).
 * Throttle threshold: MB (Plan 511: 1024 = 1 GB at high speed, the rest of the 30,000 MB throttled).
 */
final class PwgPlanFormat implements PlanFormat
{
    private const USAGE_TYPES = ['included' => 'Included', 'separate' => 'Separate', 'ratio_bucket' => 'Ratio Bucket'];

    public const SPEEDS = ['64kbps' => '64 Kbps', '128kbps' => '128 Kbps', '256kbps' => '256 Kbps', '512kbps' => '512 Kbps',
        '1mbps' => '1 Mbps', '3mbps' => '3 Mbps', '5mbps' => '5 Mbps'];

    public const SWITCHES = ['automatic_repurchase' => 'Automatic repurchase', 'three_way_calling' => 'Three way calling',
        'voicemail' => 'Voicemail', 'wifi_calling' => 'Wifi calling', 'block_tethering' => 'Block tethering',
        'visual_voicemail' => 'Visual voicemail', 'video_compression' => 'Video compression', 'call_forwarding' => 'Call forwarding',
        'international_long_distance' => 'International long distance', 'international_roaming' => 'International roaming'];

    public function id(): string
    {
        return 'pwg-1';
    }

    public function costPerLine(): bool
    {
        return true;
    }

    public function codeField(): string
    {
        return 'plan_id';
    }

    public function nameField(): string
    {
        return 'name';
    }

    public function fields(): array
    {
        $f = [
            'plan_id' => ['General', 'Plan ID', 'text', [], true],
            'name' => ['General', 'Name', 'text', [], true],
            'description' => ['General', 'Description', 'text', [], true],
            'product_type' => ['General', 'Product Type', 'choice', ['service_plan' => 'Service Plan', 'top_up' => 'Top Up', 'master_2nd_priority' => 'Master 2nd Priority'], true],
            'billing_code' => ['General', 'Billing code', 'billing_code', [], true, 'The billing code (wholesale rate) this plan\'s lines are activated on.'],
            'retail_price' => ['General', 'Retail Price', 'money', [], true, 'PWG\'s retail price. EcoMobile\'s own prices are set on EcoMobile plans.'],
            'tax_included' => ['General', 'Tax Included?', 'bool', [], false],
            'activation_rule' => ['General', 'Activation rule', 'choice', ['active_status' => 'Active Status', 'pending_activation' => 'Pending Activation'], true],

            'voice' => ['Services', 'Voice', 'int', [], true, 'Minutes.'],
            'voice_type' => ['Services', 'Voice type', 'choice', self::USAGE_TYPES, true],
            'sms' => ['Services', 'SMS', 'int', [], true],
            'sms_type' => ['Services', 'SMS type', 'choice', self::USAGE_TYPES, true],
            'data' => ['Services', 'Data', 'int', [], true, 'MB, the total including throttled data.'],
            'data_type' => ['Services', 'Data type', 'choice', self::USAGE_TYPES, true],
            'expiration' => ['Services', 'Expiration', 'choice', ['fixed' => 'Fixed', 'calendar' => 'Calendar'], true],
            'expiration_days' => ['Services', 'Length (days)', 'int', [], true],
            'rollover' => ['Services', 'Rollover?', 'bool', [], false],
            'rollover_days' => ['Services', 'Rollover length (days)', 'int', [], false],

            'throttles' => ['Throttles', 'Throttles', 'throttles', self::SPEEDS, false, 'Speed after the threshold (MB) is used. The first threshold is the high-speed data.'],
        ];
        foreach (self::SWITCHES as $k => $label) {
            $f[$k] = ['Features', $label, 'switch', [], false];
        }
        $f['international_distance'] = ['Features', 'International Distance', 'text', [], false, 'Countries PWG shows when International long distance is on, e.g. "All Countries".'];
        $f['web_shield'] = ['Features', 'Web shield', 'choice', ['none' => 'None', 'low' => 'Low', 'medium' => 'Medium', 'high' => 'High'], true];

        return $f;
    }

    public function standard(array $v): array
    {
        $thresholds = array_map(fn ($t) => (int) $t['threshold'], $v['throttles'] ?? []);

        return [
            'code' => (string) $v['plan_id'],
            'name' => (string) $v['name'],
            'talk_minutes' => (int) $v['voice'],
            'texts' => (int) $v['sms'],
            'data_mb' => (int) $v['data'],
            'high_speed_mb' => $thresholds ? min($thresholds) : null,
            'hotspot_mb' => ! empty($v['block_tethering']) ? 0 : null,
            'validity_days' => (int) $v['expiration_days'],
            'international' => ! empty($v['international_long_distance']) || ! empty($v['international_roaming']),
            'balances_at_renewal' => ! empty($v['rollover']) ? 'carry_over' : 'reset',
            'carrier_enforces_expiry' => true,
        ];
    }

    public function explain(): array
    {
        return [
            'billing_code_id' => 'Billing code (sent at activation)',
            'data_mb' => 'Data',
            'high_speed_mb' => 'the lowest throttle threshold (none: no throttle)',
            'talk_minutes' => 'Voice',
            'texts' => 'SMS',
            'validity_days' => 'Expiration length',
            'hotspot_mb' => '0 when Block tethering is on',
            'international' => 'International long distance or roaming',
            'balances_at_renewal' => 'Rollover',
        ];
    }
}

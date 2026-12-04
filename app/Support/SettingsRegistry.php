<?php

namespace App\Support;

/**
 * Every back-office setting: group, label, type, default, limits and help text. A setting not listed here does not
 * exist. Groups appear as pages under Settings on the staff site.
 */
final class SettingsRegistry
{
    public const GROUPS = [
        'security' => 'Security',
        'plans' => 'Plans and lifecycle',
        'carriers' => 'Carriers',
    ];

    /** key => [group, label, type (int|bool|choice), default, min, max, help, choices (for choice)] */
    public const ALL = [
        'security.trusted_device_days' => ['security', 'Remember a computer for (days)', 'int', 90, 0, 365,
            'After a correct two-factor code, a computer can skip the code for this many days (the password is still needed). 0 switches "Remember this computer" off. Lowering it does not shorten computers already remembered: use "Forget" for that.'],
        'security.login_max_attempts' => ['security', 'Wrong sign-in attempts before slowing down', 'int', 5, 3, 20,
            'Per email and IP address, within a minute. The same limit applies to wrong two-factor codes.'],
        'security.code_step_minutes' => ['security', 'Minutes to enter the code after the password', 'int', 10, 2, 30,
            'After the password, the code (or the two-factor set-up) must be done within this time.'],
        'security.password_min_length' => ['security', 'Minimum password length', 'int', 12, 10, 64,
            'For new passwords. Upper- and lower-case letters and a number are always required.'],
        'security.disable_unused_days' => ['security', 'Switch off accounts unused for (days)', 'int', 60, 0, 365,
            'A staff account with no sign-in for this many days is switched off (checked daily; an account never used counts from when it was made). The last active admin is never switched off. 0 turns this off. An admin can switch an account back on.'],

        // Plans and lifecycle: company defaults; a plan can set its own (owner, Dec 3 2026: all settings).
        'plans.tax_display' => ['plans', 'Prices are shown', 'choice', 'added', null, null,
            'Whether prices are shown with tax added on top or with tax included (a plan can differ).',
            ['added' => 'Plus tax', 'included' => 'Tax included']],
        'plans.grace_days' => ['plans', 'Grace days after expiry', 'int', 0, 0, 60,
            'Days after a plan expires before the "after grace" status applies.'],
        'plans.grace_status' => ['plans', 'Line during grace', 'choice', 'suspended', null, null,
            'Whether the line keeps working during the grace days.', ['active' => 'Stays active', 'suspended' => 'Suspended (hotline)']],
        'plans.after_grace_status' => ['plans', 'Line after grace', 'choice', 'suspended', null, null,
            'What happens when the grace days are over.', ['suspended' => 'Suspended (hotline)', 'deactivated' => 'Deactivated']],
        'plans.deactivate_after_days' => ['plans', 'Deactivate after suspended (days)', 'int', 30, 1, 365,
            'A suspended line is deactivated after this many days.'],
        'plans.number_retention_days' => ['plans', 'Keep the number after deactivation (days)', 'int', 30, 0, 365,
            'How long a deactivated number can still be reactivated on the same line.'],
        'plans.reactivation_fee_cents' => ['plans', 'Reactivation fee (cents)', 'int', 0, 0, 100000,
            'Charged when a deactivated line is reactivated (e.g. 500 = $5.00).'],
        'plans.reminder_days' => ['plans', 'Renewal reminder (days before)', 'int', 3, 0, 30,
            'A reminder is sent this many days before expiry (0 = none).'],

        // Carriers (owner, Dec 4 2026).
        'carriers.activations_when_down' => ['carriers', 'Activations when a carrier is paused or down', 'choice', 'refuse', null, null,
            'Refuse: the activation or port-in is refused at once and the dealer can try again later. Queue: it waits and is sent when the carrier is back. Other requests (suspend, restore, changes) always wait in the queue.',
            ['refuse' => 'Refuse', 'queue' => 'Queue until the carrier is back']],
    ];

    /** @return array<string, string> */
    public static function choices(string $key): array
    {
        return self::ALL[$key][7] ?? [];
    }

    public static function exists(string $key): bool
    {
        return isset(self::ALL[$key]);
    }

    /** @return array<string, array> keys of one group */
    public static function group(string $group): array
    {
        return array_filter(self::ALL, fn ($s) => $s[0] === $group);
    }
}

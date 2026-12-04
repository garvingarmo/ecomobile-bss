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
    ];

    /** key => [group, label, type (int|bool), default, min, max, help] */
    public const ALL = [
        'security.trusted_device_days' => ['security', 'Remember a computer for (days)', 'int', 90, 0, 365,
            'After a correct two-factor code, a computer can skip the code for this many days (the password is still needed). 0 switches "Remember this computer" off. Lowering it does not shorten computers already remembered: use "Forget" for that.'],
        'security.login_max_attempts' => ['security', 'Wrong sign-in attempts before slowing down', 'int', 5, 3, 20,
            'Per email and IP address, within a minute. The same limit applies to wrong two-factor codes.'],
        'security.code_step_minutes' => ['security', 'Minutes to enter the code after the password', 'int', 10, 2, 30,
            'After the password, the code (or the two-factor set-up) must be done within this time.'],
        'security.password_min_length' => ['security', 'Minimum password length', 'int', 12, 10, 64,
            'For new passwords. Upper- and lower-case letters and a number are always required.'],
    ];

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

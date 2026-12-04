<?php

namespace App\Support;

use App\Models\Setting;
use App\Models\SettingChange;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Back-office settings, read everywhere with Settings::get('security.trusted_device_days').
 * Stored in the database, cached; a setting never saved has its default from SettingsRegistry.
 */
class Settings
{
    private const CACHE_KEY = 'bss-settings';

    public static function get(string $key): mixed
    {
        $def = SettingsRegistry::ALL[$key] ?? throw new InvalidArgumentException("Unknown setting {$key}.");
        $all = self::all();

        return array_key_exists($key, $all) ? self::cast($def[2], $all[$key]) : $def[3];
    }

    /** @return array<string, mixed> saved values */
    private static function all(): array
    {
        try {
            return Cache::remember(self::CACHE_KEY, 300, fn () => Setting::query()->pluck('value', 'key')->all());
        } catch (Throwable) {
            return [];   // e.g. before the migration has run: defaults
        }
    }

    /** Saves a value (validated), records the change; returns false if unchanged. */
    public static function set(string $key, mixed $value, string $by, string $reason): bool
    {
        $def = SettingsRegistry::ALL[$key] ?? throw new InvalidArgumentException("Unknown setting {$key}.");
        $value = self::cast($def[2], $value);
        if (in_array($def[2], ['int', 'money'], true) && ($value < $def[4] || $value > $def[5])) {
            throw new InvalidArgumentException($def[2] === 'money'
                ? "{$def[1]}: between \$".number_format($def[4] / 100, 2).' and $'.number_format($def[5] / 100, 2).'.'
                : "{$def[1]}: between {$def[4]} and {$def[5]}.");
        }
        if ($def[2] === 'choice' && ! array_key_exists($value, $def[7] ?? [])) {
            throw new InvalidArgumentException("{$def[1]}: not one of the choices.");
        }

        $old = self::get($key);
        if ($old === $value) {
            return false;
        }

        DB::transaction(function () use ($key, $value, $old, $by, $reason) {
            Setting::updateOrCreate(['key' => $key], ['value' => $value, 'updated_by' => mb_substr($by, 0, 150)]);
            SettingChange::create(['key' => $key, 'old_value' => $old, 'new_value' => $value,
                'by' => mb_substr($by, 0, 150), 'reason' => mb_substr($reason, 0, 255)]);
        });
        Cache::forget(self::CACHE_KEY);

        return true;
    }

    private static function cast(string $type, mixed $value): mixed
    {
        return match ($type) {
            'int', 'money' => (int) $value,
            'bool' => (bool) $value,
            'choice' => (string) $value,
            default => $value,
        };
    }
}

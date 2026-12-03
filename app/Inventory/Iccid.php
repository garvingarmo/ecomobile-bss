<?php

namespace App\Inventory;

/**
 * ICCID helpers. Aggregator files and dealers write ICCIDs with or without the final Luhn check digit (19 or 20
 * digits), so a look-up tries both forms.
 */
final class Iccid
{
    /** Digits only; null when it cannot be an ICCID (18–22 digits starting with 89). */
    public static function clean(string $value): ?string
    {
        $digits = preg_replace('/\D/', '', $value) ?? '';

        return preg_match('/^89\d{16,20}$/', $digits) ? $digits : null;
    }

    public static function luhnDigit(string $digits): int
    {
        $sum = 0;
        $double = true; // the check digit will be appended, so the right-most digit here is doubled
        for ($i = strlen($digits) - 1; $i >= 0; $i--) {
            $d = (int) $digits[$i];
            if ($double) {
                $d *= 2;
                if ($d > 9) {
                    $d -= 9;
                }
            }
            $sum += $d;
            $double = ! $double;
        }

        return (10 - $sum % 10) % 10;
    }

    /**
     * The forms to look for: as written; without the last digit if that digit is a valid check digit; with a check
     * digit added.
     *
     * @return list<string>
     */
    public static function candidates(string $value): array
    {
        $iccid = self::clean($value);
        if ($iccid === null) {
            return [];
        }

        $forms = [$iccid];
        $body = substr($iccid, 0, -1);
        if (self::luhnDigit($body) === (int) substr($iccid, -1)) {
            $forms[] = $body;
        }
        $forms[] = $iccid.self::luhnDigit($iccid);

        return array_values(array_unique($forms));
    }
}

<?php

namespace App\Carriers\PlanFormats;

use App\Models\Carrier;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Which carrier has its own plan format, plus the form handling shared by every format. */
final class PlanFormats
{
    /** carrier code → format class. Carriers not listed use the general carrier-plan form. */
    public const BY_CARRIER = ['pwg' => PwgPlanFormat::class];

    public static function for(Carrier $carrier): ?PlanFormat
    {
        $class = self::BY_CARRIER[$carrier->code] ?? null;

        return $class ? new $class : null;
    }

    /** Validation rules for a format's fields (form names: v[key]; throttles: v[throttles][i][speed|threshold]). */
    public static function rules(PlanFormat $format): array
    {
        $rules = [];
        foreach ($format->fields() as $key => [, , $type, $options, $required]) {
            $req = $required ? 'required' : 'nullable';
            $rules["v.{$key}"] = match ($type) {
                'text' => [$req, 'string', 'max:150'],
                'textarea' => [$req, 'string', 'max:2000'],
                'int' => [$req, 'integer', 'min:0', 'max:100000000'],
                'money' => [$req, 'numeric', 'min:0', 'max:100000'],
                'choice' => [$req, Rule::in(array_keys($options))],
                'bool', 'switch' => ['nullable', 'boolean'],
                'throttles' => ['nullable', 'array', 'max:10'],
            };
            if ($type === 'throttles') {
                $rules["v.{$key}.*.speed"] = ['nullable', 'required_with:v.'.$key.'.*.threshold', Rule::in(array_keys($options))];
                $rules["v.{$key}.*.threshold"] = ['nullable', 'required_with:v.'.$key.'.*.speed', 'integer', 'min:0', 'max:100000000'];
            }
        }

        return $rules;
    }

    /** The carrier's values from the form, typed; empty throttle rows dropped. */
    public static function values(PlanFormat $format, Request|array $input): array
    {
        $in = $input instanceof Request ? (array) $input->input('v', []) : $input;
        $out = [];
        foreach ($format->fields() as $key => [, , $type]) {
            $val = $in[$key] ?? null;
            $out[$key] = match ($type) {
                'int' => $val === null || $val === '' ? null : (int) $val,
                'money' => $val === null || $val === '' ? null : number_format((float) $val, 2, '.', ''),   // "11.00", as shown
                'bool', 'switch' => (bool) $val && $val !== '0',
                'throttles' => array_values(array_map(fn ($t) => ['speed' => $t['speed'], 'threshold' => (int) $t['threshold']],
                    array_filter((array) $val, fn ($t) => is_array($t) && ($t['speed'] ?? '') !== '' && ($t['threshold'] ?? '') !== ''))),
                default => $val === null ? null : trim((string) $val),
            };
        }

        return $out;
    }

    /** A value as the carrier shows it (choice labels, Yes/No, throttle list). */
    public static function display(PlanFormat $format, string $key, mixed $value): string
    {
        [, , $type, $options] = $format->fields()[$key];

        return match ($type) {
            'choice' => $options[$value] ?? (string) $value,
            'bool', 'switch' => $value ? 'Yes' : 'No',
            'money' => $value === null ? '' : '$'.number_format((float) $value, 2),
            'int' => $value === null ? '' : number_format((int) $value),
            'throttles' => implode(', ', array_map(fn ($t) => ($options[$t['speed']] ?? $t['speed']).' after '.number_format($t['threshold']).' MB', $value ?? [])) ?: 'None',
            default => (string) $value,
        };
    }
}

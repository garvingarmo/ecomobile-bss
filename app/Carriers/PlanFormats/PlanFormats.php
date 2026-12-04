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

    /** The format's fields, with the carrier's live billing codes as the options of a billing_code field. */
    public static function fields(PlanFormat $format, Carrier $carrier): array
    {
        $fields = $format->fields();
        foreach ($fields as $k => $d) {
            if ($d[2] === 'billing_code') {
                $fields[$k][3] = $carrier->billingCodes()->where('status', 'live')->orderBy('code')->get()
                    ->mapWithKeys(fn ($c) => [$c->code => $c->code.' · '.$c->name.(($m = $c->costOn()) !== null ? ' · $'.number_format($m / 100, 2) : '')])->all();
            }
        }

        return $fields;
    }

    /** Validation rules for a format's fields (form names: v[key]; throttles: v[throttles][i][speed|threshold]). */
    public static function rules(PlanFormat $format, Carrier $carrier): array
    {
        $rules = [];
        foreach (self::fields($format, $carrier) as $key => [, , $type, $options, $required]) {
            $req = $required ? 'required' : 'nullable';
            $rules["v.{$key}"] = match ($type) {
                'text' => [$req, 'string', 'max:150'],
                'textarea' => [$req, 'string', 'max:2000'],
                'int' => [$req, 'integer', 'min:0', 'max:100000000'],
                'money' => [$req, 'numeric', 'min:0', 'max:100000'],
                'choice', 'billing_code' => [$req, Rule::in(array_keys($options))],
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
                'billing_code' => $val === null || $val === '' ? null : strtoupper(trim((string) $val)),
                'throttles' => array_values(array_map(fn ($t) => ['speed' => $t['speed'], 'threshold' => (int) $t['threshold']],
                    array_filter((array) $val, fn ($t) => is_array($t) && ($t['speed'] ?? '') !== '' && ($t['threshold'] ?? '') !== ''))),
                default => $val === null ? null : trim((string) $val),
            };
        }

        return $out;
    }

    /** A value as the carrier shows it (choice labels, Yes/No, throttle list). */
    /** The billing code id for the values' billing_code field (null when the format has none). */
    public static function billingCodeId(PlanFormat $format, Carrier $carrier, array $values): ?int
    {
        foreach ($format->fields() as $k => $d) {
            if ($d[2] === 'billing_code' && ! empty($values[$k])) {
                return $carrier->billingCodes()->where('code', $values[$k])->value('id');
            }
        }

        return null;
    }

    public static function display(PlanFormat $format, string $key, mixed $value): string
    {
        [, , $type, $options] = $format->fields()[$key];

        return match ($type) {
            'choice' => $options[$value] ?? (string) $value,
            'billing_code' => (string) $value,
            'bool', 'switch' => $value ? 'Yes' : 'No',
            'money' => $value === null ? '' : '$'.number_format((float) $value, 2),
            'int' => $value === null ? '' : number_format((int) $value),
            'throttles' => implode(', ', array_map(fn ($t) => ($options[$t['speed']] ?? $t['speed']).' after '.number_format($t['threshold']).' MB', $value ?? [])) ?: 'None',
            default => (string) $value,
        };
    }
}

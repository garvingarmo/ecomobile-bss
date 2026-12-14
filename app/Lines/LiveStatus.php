<?php

namespace App\Lines;

use App\Models\Line;
use App\Suppliers\Suppliers;
use Throwable;

/**
 * Live status of a line the BSS runs (owner, Dec 14 2026: as complete as the carrier's own portal): the carrier's line
 * details, its network record and its data usage, asked one after the other (read-only). Each part that fails is noted
 * and the others are still shown.
 *
 * @return array{sections: array<string, array<string, string>>, features: list<string>, purchases: list<array>, notes: list<string>}
 */
final class LiveStatus
{
    public function __construct(private readonly Suppliers $suppliers) {}

    public function forLine(Line $line): array
    {
        $s = $this->suppliers->get((string) $line->carrier->code);
        $msisdn = (string) $line->msisdn;
        $notes = [];
        $ask = function (string $what, callable $fn) use (&$notes) {
            try {
                $r = $fn();
            } catch (Throwable $e) {
                $notes[] = $what.': not available ('.mb_substr($e->getMessage(), 0, 120).')';

                return null;
            }
            if (! $r->ok()) {
                $notes[] = $what.': '.($r->unknown() ? 'no answer' : rtrim($r->errorMessage ?? $r->errorCode ?? 'refused', '.'));

                return null;
            }

            return $r->data;
        };

        $info = $ask('Line details', fn () => $s->lineInquiry($msisdn)) ?? [];
        $hlr = $ask('Network record', fn () => $s->queryHlr($msisdn, (string) $line->iccid)) ?? [];
        $usage = $ask('Data usage', fn () => $s->queryUsage($msisdn)) ?? [];
        if ($info === [] && $hlr === [] && $usage === []) {
            throw new LineProblem('The carrier did not answer: '.implode('; ', $notes).'.');
        }

        self::rememberImei($line, ($info['imei'] ?? null) ?: ($hlr['imei'] ?? null));
        $bal = (array) ($info['balance'] ?? []);
        $sections = [
            'Status' => [
                'Network (T-Mobile) status' => self::word($info['carrier_status'] ?? null),
                'OCS (billing) status' => self::word($info['ocs_status'] ?? null),
                'SIM status' => $hlr['sim_status'] ?? null,
                'Hotline' => ! empty($info['hotline_number']) ? 'On, to '.$info['hotline_number'] : ($info !== [] ? 'Off' : null),
            ],
            'Plan and balances' => [
                'Plan' => trim(($info['plan_code'] ?? '').' · '.($info['plan_name'] ?? ''), ' ·') ?: null,
                'Billing code at the carrier' => $info['billing_code'] ?? null,
                'Rate plan' => $info['rate_plan'] ?? null,
                'Plan valid to' => $info['plan_valid_to'] ?? null,
                'Bill cycle day' => $info['bill_cycle_day'] ?? null,
                'Talk balance' => isset($bal['talk']) && is_numeric($bal['talk']) ? number_format((float) $bal['talk']).' min' : ($bal['talk'] ?? null),
                'Text balance' => isset($bal['text']) && is_numeric($bal['text']) ? number_format((float) $bal['text']).' texts' : ($bal['text'] ?? null),
                'Data balance' => isset($bal['data']) && is_numeric($bal['data']) ? self::amount('BYTE', (string) $bal['data']) : ($bal['data'] ?? null),
            ],
            'Data usage' => [
                'Type' => $usage['type'] ?? null,
                'Limit' => $usage['limit'] ?? null,
                'Used' => $usage['used'] ?? null,
                'Usage status' => $usage['usage_status'] ?? null,
                'Speed SOC' => $usage['soc'] ?? null,
            ],
            'Network' => [
                'Number' => $info['msisdn'] ?? $hlr['msisdn'] ?? null,
                'SIM (ICCID)' => $info['iccid'] ?? $hlr['iccid'] ?? null,
                'Phone (IMEI)' => ($info['imei'] ?? null) ?: ($hlr['imei'] ?? null) ?: 'Not seen by the network',
                'IMSI' => $hlr['imsi'] ?? null,
                'E911 address at the carrier' => $info['e911'] ?? null,
            ],
        ];
        $sections = array_filter(array_map(fn ($f) => array_filter($f, fn ($v) => $v !== null && $v !== ''), $sections));
        $queued = count(array_filter((array) ($info['purchases'] ?? []), fn ($p) => self::queued($p)));
        if ($queued > 0) {
            $sections['Plan and balances']['Queued plans'] = $queued.' (bought, not started yet: they start when the current plan ends)';
        }
        $features = array_values(array_unique(array_merge((array) ($info['features'] ?? []), (array) ($hlr['features'] ?? []))));
        sort($features);

        return ['sections' => $sections, 'features' => $features, 'purchases' => (array) ($info['purchases'] ?? []), 'notes' => $notes];
    }

    /**
     * The IMEI the network last saw on the line (Live status or Network lookup), kept a week: the Lines tab's phone
     * check uses it (owner, Dec 14 2026). The line's own IMEI (staff, device swap) is not changed.
     */
    public static function rememberImei(Line $line, ?string $imei): void
    {
        $imei = preg_replace('/\D/', '', (string) $imei);
        if (strlen($imei) >= 14) {
            \Illuminate\Support\Facades\Cache::put('line-network-imei:'.$line->id, ['imei' => $imei, 'at' => now()->toIso8601String()], now()->addDays(7));
        }
    }

    /** @return array{imei: string, at: string}|null */
    public static function networkImei(Line $line): ?array
    {
        return \Illuminate\Support\Facades\Cache::get('line-network-imei:'.$line->id);
    }

    /** A balance as the carrier counts it, in plain words (seconds as minutes, bytes as MB / GB). */
    public static function amount(string $uom, string $value): string
    {
        $n = is_numeric($value) ? (float) $value : null;
        if ($n === null) {
            return trim($value.' '.strtolower($uom));
        }

        return match (strtoupper($uom)) {
            'SECOND', 'SECONDS' => number_format($n / 60).' min',
            'BYTE', 'BYTES' => self::bytes($n),
            'KB', 'KILOBYTE' => self::bytes($n * 1024),
            'MB', 'MEGABYTE' => self::bytes($n * 1048576),
            'SMS', 'MESSAGE', 'MESSAGES', 'UNIT', 'UNITS', 'EVENT' => number_format($n).' texts',
            default => number_format($n).' '.strtolower($uom),
        };
    }

    /** A purchase not started yet (PWG sends its dates as 0000-00-00). */
    public static function queued(array $p): bool
    {
        $b = $p['balances'][0] ?? null;

        return $b !== null && (empty($b['to']) || str_starts_with((string) $b['to'], '0000'));
    }

    private static function bytes(float $b): string
    {
        return $b >= 1073741824 ? number_format($b / 1073741824, 2).' GB' : number_format($b / 1048576, 1).' MB';
    }

    private static function word(?string $v): ?string
    {
        return $v === null || $v === '' ? null : ucfirst(strtolower($v));
    }
}

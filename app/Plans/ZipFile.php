<?php

namespace App\Plans;

use App\Models\ServiceZip;
use Illuminate\Support\Facades\DB;

/**
 * A ZIP list (Excel .xlsx, or CSV comma / tab / semicolon) for the service area: PWG's T-Mobile footprint (owner, Dec 10 2026). The
 * header needs a ZIP and a state column (zip / zipcode / zip code / postal code, state / st); city, county and active
 * are optional. Used by the Service area page upload and by zips:import.
 */
final class ZipFile
{
    private const ZIP = ['zip', 'zipcode', 'zip_code', 'postalcode', 'postal_code', 'zip5'];

    private const STATE = ['state', 'st', 'state_code', 'statecode', 'stateabbr', 'state_abbr', 'stateabbrv', 'state_abbrv'];

    /** @return array{rows: array<string, array>, bad: int, has_active: bool, error: ?string, states: array<string, int>} */
    public static function read(string $path): array
    {
        $out = ['rows' => [], 'bad' => 0, 'has_active' => false, 'error' => null, 'states' => []];
        if (\App\Support\Xlsx::is($path)) {   // an Excel file (PWG sends the footprint as .xlsx): its first sheet
            $csv = tempnam(sys_get_temp_dir(), 'zipcsv');
            try {
                \App\Support\Xlsx::toCsv($path, $csv);
                $read = self::read($csv);
            } catch (\Throwable $e) {
                $read = ['error' => 'The Excel file could not be read: '.$e->getMessage()] + $out;
            } finally {
                @unlink($csv);
            }

            return $read;
        }
        $raw = @file_get_contents($path);
        if ($raw === false || trim($raw) === '') {
            return ['error' => 'The file is empty or could not be read.'] + $out;
        }
        if (str_starts_with($raw, "\xFF\xFE") || str_starts_with($raw, "\xFE\xFF")) {
            $raw = mb_convert_encoding(substr($raw, 2), 'UTF-8', str_starts_with($raw, "\xFF\xFE") ? 'UTF-16LE' : 'UTF-16BE');
        }
        $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw);
        $lines = preg_split('/\r\n|\r|\n/', $raw);
        $first = (string) array_shift($lines);
        $delim = collect([',', "\t", ';', '|'])->sortByDesc(fn ($d) => substr_count($first, $d))->first();
        $norm = fn ($h) => preg_replace('/[^a-z0-9_]/', '', str_replace(' ', '_', strtolower(trim((string) $h))));
        $header = array_map($norm, str_getcsv($first, $delim, '"', ''));
        $find = fn (array $names) => collect($header)->search(fn ($h) => in_array($h, $names, true) || in_array(str_replace('_', '', $h), $names, true));
        $zi = $find(self::ZIP);
        $si = $find(self::STATE);
        if ($zi === false || $si === false) {
            return ['error' => 'The first row needs a ZIP column and a state column. Found: '.implode(', ', array_filter($header))] + $out;
        }
        $ci = $find(['city', 'primary_city', 'cityname', 'city_name']);
        $ki = $find(['county', 'countyname', 'county_name']);
        $ai = $find(['active']);
        $out['has_active'] = $ai !== false;
        foreach ($lines as $line) {
            if (trim($line) === '') {
                continue;
            }
            $c = str_getcsv($line, $delim, '"', '');
            $digits = preg_replace('/\D/', '', (string) ($c[$zi] ?? ''));
            $zip = strlen($digits) >= 3 && strlen($digits) <= 5 ? str_pad($digits, 5, '0', STR_PAD_LEFT) : (strlen($digits) === 9 ? substr($digits, 0, 5) : '');
            $state = strtoupper(trim((string) ($c[$si] ?? '')));
            if ($zip === '' || ! preg_match('/^[A-Z]{2}$/', $state)) {
                $out['bad']++;

                continue;
            }
            $row = ['zip' => $zip, 'state' => $state, 'city' => $ci !== false ? (mb_substr(trim((string) ($c[$ci] ?? '')), 0, 80) ?: null) : null,
                'county' => $ki !== false ? (mb_substr(trim((string) ($c[$ki] ?? '')), 0, 80) ?: null) : null];
            if ($ai !== false) {
                $row['active'] = in_array(strtolower(trim((string) ($c[$ai] ?? ''))), ['1', 'y', 'yes', 'true', 'on'], true);
            }
            $out['rows'][$zip] = $row;
        }
        foreach ($out['rows'] as $r) {
            $out['states'][$r['state']] = ($out['states'][$r['state']] ?? 0) + 1;
        }
        ksort($out['states']);

        return $out;
    }

    /**
     * What saving the file would do. $offMissing: listed ZIPs that are not in the file are switched off.
     *
     * @return array{in_file: int, new: int, existing: int, bad: int, switched_off: int}
     */
    public static function preview(array $f, bool $offMissing): array
    {
        $existing = 0;
        foreach (array_chunk(array_keys($f['rows']), 1000) as $chunk) {
            $existing += ServiceZip::whereIn('zip', $chunk)->count();
        }

        return ['in_file' => count($f['rows']), 'new' => count($f['rows']) - $existing, 'existing' => $existing, 'bad' => $f['bad'],
            'switched_off' => $offMissing ? self::missingActive($f)->count() : 0];
    }

    /** Saves the file: new ZIPs on (unless the file says), listed ZIPs updated (their on / off kept unless the file has "active"). */
    public static function save(array $f, bool $offMissing): array
    {
        $p = self::preview($f, $offMissing);
        $now = now();
        DB::transaction(function () use ($f, $offMissing, $now) {
            $update = ['state', 'city', 'county', 'updated_at'];
            if ($f['has_active']) {
                $update[] = 'active';
            }
            foreach (array_chunk(array_values($f['rows']), 1000) as $chunk) {
                ServiceZip::upsert(array_map(fn ($r) => $r + ['active' => true, 'created_at' => $now, 'updated_at' => $now], $chunk), ['zip'], $update);
            }
            if ($offMissing) {
                foreach (self::missingActive($f)->chunk(1000) as $chunk) {
                    ServiceZip::whereIn('zip', $chunk->all())->update(['active' => false, 'updated_at' => $now]);
                }
            }
        });

        return $p;
    }

    private static function missingActive(array $f)
    {
        return ServiceZip::where('active', true)->pluck('zip')->reject(fn ($z) => isset($f['rows'][(string) $z]))->values();
    }
}

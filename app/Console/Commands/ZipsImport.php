<?php

namespace App\Console\Commands;

use App\Models\ServiceZip;
use Illuminate\Console\Command;
use SplFileObject;

/**
 * Loads the ZIP service area from a CSV (header row with zip, state; city, county and active are optional).
 * Dry run unless --apply. Existing ZIPs are updated (city / county / state); their on / off is kept unless the file has
 * an "active" column.
 */
class ZipsImport extends Command
{
    protected $signature = 'zips:import {file} {--apply : write; without it nothing is changed}';

    protected $description = 'Load the ZIP service area from a CSV file (dry run unless --apply)';

    public function handle(): int
    {
        $file = new SplFileObject($this->argument('file'));
        $file->setFlags(SplFileObject::READ_CSV | SplFileObject::SKIP_EMPTY | SplFileObject::READ_AHEAD | SplFileObject::DROP_NEW_LINE);
        $header = null;
        $rows = [];
        $bad = 0;
        foreach ($file as $cells) {
            if (! is_array($cells) || $cells === [null]) {
                continue;
            }
            if ($header === null) {
                $header = array_map(fn ($h) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $h))), $cells);
                if (! in_array('zip', $header, true) || ! in_array('state', $header, true)) {
                    $this->error('The header needs "zip" and "state" columns. Found: '.implode(', ', $header));

                    return self::FAILURE;
                }

                continue;
            }
            $r = array_combine($header, array_pad(array_slice($cells, 0, count($header)), count($header), ''));
            $digits = preg_replace('/\D/', '', (string) $r['zip']);
            $zip = strlen($digits) >= 3 ? str_pad($digits, 5, '0', STR_PAD_LEFT) : '';   // Excel drops leading zeros: 1001 → 01001
            $state = strtoupper(trim((string) $r['state']));
            if (! preg_match('/^\d{5}$/', $zip) || ! preg_match('/^[A-Z]{2}$/', $state)) {
                $bad++;

                continue;
            }
            $rows[$zip] = ['zip' => $zip, 'state' => $state, 'city' => trim((string) ($r['city'] ?? '')) ?: null,
                'county' => trim((string) ($r['county'] ?? '')) ?: null]
                + (array_key_exists('active', $r) ? ['active' => in_array(strtolower(trim((string) $r['active'])), ['1', 'y', 'yes', 'true', 'on'], true)] : []);
        }

        $existing = ServiceZip::whereIn('zip', array_keys($rows))->count();
        $this->line($this->option('apply') ? 'APPLY' : 'DRY RUN (nothing changed; add --apply)');
        $this->table(['', 'ZIPs'], [['In file (valid)', count($rows)], ['New', count($rows) - $existing], ['Already listed (updated)', $existing], ['Not a ZIP / state', $bad]]);

        if ($this->option('apply')) {
            foreach (array_chunk($rows, 1000, true) as $chunk) {
                foreach ($chunk as $row) {
                    ServiceZip::updateOrCreate(['zip' => $row['zip']], $row);
                }
            }
            $this->info('Done.');
        }

        return self::SUCCESS;
    }
}

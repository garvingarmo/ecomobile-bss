<?php

namespace App\Console\Commands;

use App\Plans\ZipFile;
use Illuminate\Console\Command;

/**
 * Loads the service area (PWG's T-Mobile footprint) from a CSV: a ZIP and a state column; city, county and active are
 * optional. Dry run unless --apply. Listed ZIPs are updated; their on / off is kept unless the file has "active".
 * The Service area page does the same by upload (App\Plans\ZipFile).
 */
class ZipsImport extends Command
{
    protected $signature = 'zips:import {file} {--apply : write; without it nothing is changed} {--off-missing : switch off listed ZIPs that are not in the file}';

    protected $description = 'Load the ZIP service area from a CSV file (dry run unless --apply)';

    public function handle(): int
    {
        $f = ZipFile::read((string) $this->argument('file'));
        if ($f['error']) {
            $this->error($f['error']);

            return self::FAILURE;
        }
        $off = (bool) $this->option('off-missing');
        $apply = (bool) $this->option('apply');
        $p = $apply ? ZipFile::save($f, $off) : ZipFile::preview($f, $off);
        $this->line($apply ? 'APPLY' : 'DRY RUN (nothing changed; add --apply)');
        $this->table(['', 'ZIPs'], [['In file (valid)', $p['in_file']], ['New', $p['new']], ['Already listed (updated)', $p['existing']],
            ['Not a ZIP / state', $p['bad']], ['Switched off (not in the file)', $p['switched_off']]]);
        $this->line('States: '.collect($f['states'])->map(fn ($n, $s) => "{$s} {$n}")->implode(', '));
        if ($apply) {
            $this->info('Done.');
        }

        return self::SUCCESS;
    }
}

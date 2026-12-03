<?php

namespace App\Console\Commands;

use App\Inventory\ImportReport;
use App\Inventory\SimImporter;
use Illuminate\Console\Command;
use Throwable;

/**
 * Adds an aggregator's SIM or eSIM file to inventory. A dry run unless --apply.
 */
class SimsImport extends Command
{
    protected $signature = 'sims:import
        {file : CSV file with a header row}
        {--supplier= : 321, pwg or bc}
        {--type= : physical or esim}
        {--reference= : the aggregator\'s order / batch number}
        {--by= : who is importing (name)}
        {--iccid-column= : header of the ICCID column, if not guessed}
        {--code-column= : eSIM: header of the activation code (LPA) column}
        {--smdp-column= : eSIM: header of the SM-DP+ address column}
        {--matching-column= : eSIM: header of the matching ID column}
        {--sku-column= : header of the SKU / product code column}
        {--imsi-column= : header of the IMSI column}
        {--apply : add the SIMs; without it nothing is changed}';

    protected $description = 'Import an aggregator\'s SIM or eSIM file into inventory (dry run unless --apply)';

    public function handle(SimImporter $importer): int
    {
        foreach (['supplier', 'type'] as $required) {
            if (! $this->option($required)) {
                $this->error("--{$required} is required.");

                return self::FAILURE;
            }
        }
        if ($this->option('apply') && (! $this->option('reference') || ! $this->option('by'))) {
            $this->error('--reference and --by are required with --apply.');

            return self::FAILURE;
        }

        $columns = [
            'iccid' => $this->option('iccid-column'), 'code' => $this->option('code-column'),
            'smdp' => $this->option('smdp-column'), 'matching' => $this->option('matching-column'),
            'sku' => $this->option('sku-column'), 'imsi' => $this->option('imsi-column'),
        ];

        try {
            $report = $this->option('apply')
                ? $importer->import($this->argument('file'), $this->option('supplier'), $this->option('type'),
                    $this->option('reference'), $this->option('by'), $columns)
                : $importer->check($this->argument('file'), $this->option('supplier'), $this->option('type'), $columns);
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->show($report);

        return self::SUCCESS;
    }

    private function show(ImportReport $r): void
    {
        $this->line($r->applied ? 'APPLIED' : 'DRY RUN (nothing changed; add --apply to import)');
        $this->line('Columns used: '.implode(', ', array_map(fn ($k, $v) => "{$k}={$v}", array_keys(array_filter($r->columns)), array_filter($r->columns))));
        $this->table(['', 'Rows'], [
            ['In file', $r->rowsInFile],
            [$r->applied ? 'Added' : 'Would add', count($r->toAdd)],
            ['Already in inventory', count($r->alreadyInInventory)],
            ['Duplicate in file', count($r->duplicateInFile)],
            ['Not an ICCID', count($r->invalid)],
            ['eSIM without activation code', count($r->missingCode)],
        ]);

        $lines = fn (array $l) => implode(', ', array_slice($l, 0, 10)).(count($l) > 10 ? ', ...' : '');
        if ($r->invalid) {
            $this->warn('Not an ICCID, file lines: '.$lines($r->invalid));
        }
        if ($r->missingCode) {
            $this->warn('No activation code, file lines: '.$lines($r->missingCode));
        }
        if ($r->duplicateInFile) {
            $this->warn('Duplicate, file lines: '.$lines($r->duplicateInFile));
        }
        if ($r->batchId) {
            $this->info("Batch {$r->batchId}.");
        }
    }
}

<?php

namespace App\Console\Commands;

use App\Inventory\SimCodes;
use Illuminate\Console\Command;
use Throwable;

/**
 * Staff: show a SIM's codes (PIN1 / PUK1 / PIN2 / PUK2). Every use is recorded (who, why).
 */
class SimCodesCommand extends Command
{
    protected $signature = 'sim:codes {iccid} {--by= : who is asking} {--reason= : why (e.g. "customer locked, ticket 123")}
        {--supplier= : ask this aggregator live for a SIM that is not in inventory}';

    protected $description = 'Staff: show a SIM\'s PIN / PUK codes (every use is recorded)';

    public function handle(SimCodes $codes): int
    {
        try {
            $result = $this->option('supplier')
                ? $codes->live($this->option('supplier'), $this->argument('iccid'), (string) $this->option('by'), (string) $this->option('reason'))
                : $codes->get($this->argument('iccid'), (string) $this->option('by'), (string) $this->option('reason'));
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if (! $result['found']) {
            $this->warn($result['message']);

            return self::FAILURE;
        }

        $this->line("SIM {$result['iccid']} (from {$result['source']}; this access is recorded)");
        foreach ($result['codes'] as $name => $value) {
            $this->line(sprintf('  %-5s %s', strtoupper($name), $value ?? '-'));
        }

        return self::SUCCESS;
    }
}

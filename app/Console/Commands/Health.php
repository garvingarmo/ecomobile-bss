<?php

namespace App\Console\Commands;

use App\Support\HealthCheck;
use Illuminate\Console\Command;

/**
 * READ-ONLY health check of the installation. Prints OK / PROBLEM per item, never a secret value.
 */
class Health extends Command
{
    protected $signature = 'bss:health';

    protected $description = 'READ-ONLY: check the database, Redis, cache, queue and aggregator settings';

    public function handle(HealthCheck $health): int
    {
        $this->line('EcoMobile BSS health (environment: '.app()->environment().', debug: '.(config('app.debug') ? 'ON' : 'off').')');

        $problems = 0;
        foreach ($health->run() as $r) {
            $problems += $r['ok'] ? 0 : 1;
            $this->line(sprintf('  %-8s %-24s %s', $r['ok'] ? 'OK' : 'PROBLEM', $r['name'], $r['detail']));
        }

        $this->line($problems ? "{$problems} problem(s)." : 'All OK.');

        return $problems ? self::FAILURE : self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Billing\Autopay;
use Illuminate\Console\Command;

/** BSS autopay (docs/payments.md): charges main cards before plans expire, for accounts the BSS runs. Hourly. */
class AutopayRun extends Command
{
    protected $signature = 'autopay:run';

    protected $description = 'Autopay: charge the main card of accounts with autopay on for renewals due soon (accounts the BSS runs)';

    public function handle(Autopay $autopay): int
    {
        $r = $autopay->run();
        $this->line("Charged {$r['charged']}; wallet already enough {$r['covered']}; declined {$r['declined']}; no card {$r['no_card']}.");

        return self::SUCCESS;
    }
}

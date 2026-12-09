<?php

namespace App\Console\Commands;

use App\Ild\IldService;
use Illuminate\Console\Command;

/** Every BSS-run PWG line has its NetworkIP PIN linked to its number (scheduled every 15 minutes; safe to run any time). */
class IldEnsure extends Command
{
    protected $signature = 'ild:ensure {--limit=50}';

    protected $description = 'Create / re-link NetworkIP PINs for lines that need it';

    public function handle(IldService $ild): int
    {
        $r = $ild->run((int) $this->option('limit'));
        $this->line("Checked {$r['checked']}: {$r['done']} done, {$r['failed']} failed (tried again later).");

        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Lines\LineService;
use Illuminate\Console\Command;

/** Daily safeguard (decision 32): flags any line on its carrier's suspend-plan billing code that is not suspended. Read-only except the flag. */
class LinesCheck extends Command
{
    protected $signature = 'lines:check';

    protected $description = 'Flag BSS lines on the suspend billing code that are not suspended (urgent)';

    public function handle(LineService $lines): int
    {
        $n = $lines->checkSuspendCodes();
        $this->line($n ? "{$n} line(s) flagged as urgent." : 'No line on the suspend billing code outside suspension.');

        return $n ? self::FAILURE : self::SUCCESS;
    }
}

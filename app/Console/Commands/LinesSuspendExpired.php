<?php

namespace App\Console\Commands;

use App\Lines\LineService;
use Illuminate\Console\Command;

/** Moves prepaid BSS lines whose plan expired unpaid to their carrier's suspend plan (decision 33). Runs every 15 minutes. */
class LinesSuspendExpired extends Command
{
    protected $signature = 'lines:suspend-expired';

    protected $description = 'Suspend BSS lines whose prepaid plan has expired unpaid (carrier suspend plan, e.g. PWG 888)';

    public function handle(LineService $lines): int
    {
        [$done, $failed] = $lines->suspendExpired();
        $this->line("{$done} line(s) suspended, {$failed} could not be (see each line's attention note).");

        return self::SUCCESS;
    }
}

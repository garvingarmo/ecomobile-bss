<?php

namespace App\Console\Commands;

use App\Lines\LineService;
use Illuminate\Console\Command;

/** Open port-ins: asks the carrier where each stands; completes, flags or auto-cancels them. */
class LinesCheckPorts extends Command
{
    protected $signature = 'lines:check-ports';

    protected $description = 'Check open port-ins at the carrier (completed, needs a fix, cancelled; auto-cancel after 30 days)';

    public function handle(LineService $lines): int
    {
        $c = $lines->checkPorts();
        $this->line("Checked {$c['checked']}: {$c['completed']} completed, {$c['needs_fix']} need a fix, {$c['cancelled']} cancelled, {$c['errors']} errors.");

        return self::SUCCESS;
    }
}

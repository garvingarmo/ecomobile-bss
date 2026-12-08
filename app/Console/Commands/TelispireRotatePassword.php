<?php

namespace App\Console\Commands;

use App\Integrations\TelispirePassword;
use Illuminate\Console\Command;

/** Changes the Telispire password on the 1st of the month (or when a run was missed); never prints it. */
class TelispireRotatePassword extends Command
{
    protected $signature = 'telispire:rotate-password {--force : change it now, whatever the date}';

    protected $description = 'Change the Telispire password (monthly; Telispire locks passwords older than 30 days)';

    public function handle(TelispirePassword $rotation): int
    {
        $r = $rotation->run((bool) $this->option('force'), 'BSS (automatic)');
        $this->line($r['title'].': '.$r['detail']);

        return $r['tone'] === 'bad' ? self::FAILURE : self::SUCCESS;
    }
}

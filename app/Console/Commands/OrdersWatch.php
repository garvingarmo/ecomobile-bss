<?php

namespace App\Console\Commands;

use App\Orders\OrderWatch;
use Illuminate\Console\Command;

class OrdersWatch extends Command
{
    protected $signature = 'orders:watch {--limit=20}';

    protected $description = 'Follow unfinished order lines: no-answer activations, top-ups not through; alert and give up on time';

    public function handle(OrderWatch $watch): int
    {
        $c = $watch->run((int) $this->option('limit'));
        $this->line("Checked {$c['checked']}: {$c['activated']} activated, {$c['failed']} not activated, {$c['alerted']} flagged, {$c['gave_up']} given up.");

        return self::SUCCESS;
    }
}

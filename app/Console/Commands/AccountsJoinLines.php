<?php

namespace App\Console\Commands;

use App\Models\Customer;
use App\Models\Line;
use App\Models\LineEvent;
use App\Telgoo5\Bridge;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Put a family's lines on one account (owner, Dec 9 2026: the 4 multi-line accounts are known; Telgoo5's download does
 * not show which lines belong together). The main line's account keeps the lines; an account left with no line is
 * closed. Dry run unless --apply. Later refreshes from Telgoo5 keep a line on the account it was moved to.
 */
class AccountsJoinLines extends Command
{
    protected $signature = 'accounts:join-lines {main : the main line\'s number (or its account number)} {members* : the other lines\' numbers} {--apply : move them}';

    protected $description = 'Move lines onto the main line\'s account (a family / multi-line account)';

    public function handle(): int
    {
        $main = $this->account((string) $this->argument('main'));
        if ($main === null) {
            $this->error('No account found for the main line.');

            return self::FAILURE;
        }
        $apply = (bool) $this->option('apply');
        $this->line(($apply ? 'MOVING' : 'DRY RUN (add --apply to move)').': main account '.$main->account_number.' ('.$main->lines()->count().' line(s) now).');
        $moves = [];
        foreach ((array) $this->argument('members') as $n) {
            $line = Line::where('msisdn', Bridge::ten((string) $n))->first();
            if ($line === null) {
                $this->warn('  …'.substr(Bridge::ten((string) $n), -4).': no line in service with this number.');

                continue;
            }
            if ($line->customer_id === $main->id) {
                $this->line('  '.$line->number().': already on this account.');

                continue;
            }
            $moves[] = $line;
            $this->line('  '.$line->number().': from account '.$line->customer?->account_number.' → '.$main->account_number);
        }
        if (! $apply || $moves === []) {
            return self::SUCCESS;
        }
        DB::transaction(function () use ($moves, $main) {
            foreach ($moves as $line) {
                $from = $line->customer;
                $line->update(['customer_id' => $main->id]);
                LineEvent::create(['line_id' => $line->id, 'event' => 'account_changed', 'summary' => 'Moved to account '.$main->account_number.' (family) from '.$from?->account_number,
                    'by' => 'accounts:join-lines']);
                if ($from && ! $from->lines()->exists()) {
                    $from->update(['status' => 'closed']);
                }
            }
        });
        $this->info('Moved '.count($moves).' line(s). Account '.$main->account_number.' now has '.$main->lines()->count().' lines.');

        return self::SUCCESS;
    }

    private function account(string $q): ?Customer
    {
        $n = Bridge::ten($q);
        if ($n !== '' && ($line = Line::where('msisdn', $n)->first())) {
            return $line->customer;
        }
        $acct = Customer::accountQuery($q);

        return $acct ? Customer::where('account_number', $acct)->first() : null;
    }
}

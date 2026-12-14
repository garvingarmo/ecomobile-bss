<?php

namespace App\Console\Commands;

use App\Models\Line;
use App\Models\LineEvent;
use Illuminate\Console\Command;

/**
 * Corrects a BSS line that was marked active (and renewed) although its plan never started at the carrier and nothing
 * was paid (owner, Dec 14 2026: (619) 248-0559, activated before every new line waited for payment). The line becomes
 * Pending payment, held at the carrier, with no expiry; the next payment starts it. Nothing is sent to the carrier.
 * Dry run unless --apply.
 */
class LinesMarkPending extends Command
{
    protected $signature = 'lines:mark-pending {number : the line\'s 10-digit number} {--reason= : why (kept in the line history)} {--apply : make the change (otherwise a dry run)}';

    protected $description = 'Set a BSS line back to Pending payment (plan not started, nothing paid); nothing is sent to the carrier';

    public function handle(): int
    {
        $number = substr(preg_replace('/\D/', '', (string) $this->argument('number')), -10);
        $line = Line::with(['customer', 'carrierPlan'])->where('msisdn', $number)->first();
        if ($line === null) {
            $this->error('No BSS line has that number.');

            return self::FAILURE;
        }
        if ($line->byTelgoo5()) {
            $this->error('This line is run by Telgoo5: not changed here.');

            return self::FAILURE;
        }
        if (! in_array($line->status, ['active', 'hotlined', 'pending_payment'], true)) {
            $this->error("The line is {$line->status}: only an active line is set back.");

            return self::FAILURE;
        }
        $paid = $line->customer ? \App\Models\WalletEntry::where('customer_id', $line->customer_id)->where('line_id', $line->id)->where('kind', 'debit')->count() : 0;

        $this->line('Line '.$line->number().' (line '.$line->id.', '.($line->customer?->accountLabel() ?? 'no account').')');
        $this->line('  now:   status '.$line->status.', hotlined '.($line->hotlined ? 'yes' : 'no').', paid through '.($line->paid_through?->format('M j, Y') ?? '–')
            .', carrier plan '.($line->carrierPlan?->code ?? '–').', wallet debits for the line '.$paid);
        $this->line('  after: status pending_payment, hotlined yes, paid through –, carrier plan unchanged; the next payment starts it');
        if ($paid > 0) {
            $this->warn('  The account wallet has debits for this line: check them before applying (they are not changed).');
        }
        if (! $this->option('apply')) {
            $this->info('Dry run: nothing changed. Run again with --apply to make the change.');

            return self::SUCCESS;
        }

        $before = ['status' => $line->status, 'hotlined' => $line->hotlined, 'paid_through' => $line->paid_through?->toDateTimeString()];
        $line->update(['status' => 'pending_payment', 'hotlined' => true, 'paid_through' => null, 'suspended_at' => null,
            'attention' => 'Set back to Pending payment: the plan never started at the carrier and nothing was paid. The next payment starts it.']);
        LineEvent::create(['line_id' => $line->id, 'event' => 'corrected', 'summary' => mb_substr('Set back to Pending payment (plan not started, nothing paid)'
            .($this->option('reason') ? ': '.$this->option('reason') : ''), 0, 255), 'detail' => ['before' => $before], 'by' => 'lines:mark-pending']);
        $this->info('Done: the line is Pending payment.');

        return self::SUCCESS;
    }
}

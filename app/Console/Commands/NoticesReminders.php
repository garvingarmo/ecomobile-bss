<?php

namespace App\Console\Commands;

use App\Billing\Autopay;
use App\Billing\RenewalPrice;
use App\Models\Line;
use App\Notices\Notices;
use App\Support\Settings;
use Illuminate\Console\Command;

/** Renewal reminders (accounts the BSS runs): Settings > Customer notifications "Renewal reminder (days before expiry)". Daily. */
class NoticesReminders extends Command
{
    protected $signature = 'notices:reminders';

    protected $description = 'Send renewal reminders to customers of accounts the BSS runs (once per line per plan period)';

    public function handle(Notices $notices, RenewalPrice $price): int
    {
        $days = (int) Settings::get('notices.reminder_days');
        if ($days === 0) {
            $this->line('Renewal reminders are off (Settings > Customer notifications).');

            return self::SUCCESS;
        }
        $n = 0;
        $lines = Line::with(['plan', 'customer'])->whereIn('status', ['active', 'hotlined'])->whereNotNull('paid_through')
            ->whereBetween('paid_through', [now(), now()->addDays($days)->endOfDay()])->where('managed_by', '!=', 'telgoo5')
            ->whereHas('customer', fn ($q) => $q->where('managed_by', '!=', 'telgoo5'))->get()
            ->filter(fn (Line $l) => $l->plan && $l->plan->service_type !== 'postpaid' && $l->msisdn);
        foreach ($lines as $l) {
            $autopay = RenewalPrice::autopays($l);
            $total = $price->forLine($l, null, $autopay)['total'];
            $notices->reminder($l, $total, $autopay, $autopay ? Autopay::card($l->customer) : null, (int) $l->customer->wallet_cents >= $total);
            $n++;
        }
        $this->line("Reminders checked for {$n} line(s) (each is sent once per plan period).");

        return self::SUCCESS;
    }
}

<?php

use App\Http\Controllers\Staff\InventoryController;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;

// Uploaded SIM files (they hold SIM codes) left behind by an import that was never finished: delete after a day.
Schedule::call(function () {
    $disk = Storage::disk('local');
    foreach ($disk->files(InventoryController::UPLOAD_DIR) as $file) {
        if ($disk->lastModified($file) < now()->subDay()->getTimestamp()) {
            $disk->delete($file);
        }
    }
})->hourly()->name('delete-old-sim-uploads')->withoutOverlapping();

// Carrier request queue: reopen carriers marked down, expire late requests, send what is due.
Schedule::call(fn () => app(\App\Carriers\RequestQueue::class)->tick())
    ->everyMinute()->name('carrier-queue-tick')->withoutOverlapping();

// Queue worker without a resident process (cPanel): runs every minute for up to 55 seconds.
Schedule::command('queue:work --stop-when-empty --max-time=55 --tries=1')
    ->everyMinute()->name('queue-worker')->withoutOverlapping()->runInBackground();

// Staff accounts with no sign-in for the days set in Settings → Security are switched off (owner, Dec 4 2026).
Schedule::command('staff:disable-unused')->dailyAt('03:17')->name('staff-disable-unused')->withoutOverlapping();

// Renewal reminders to customers of accounts the BSS runs (owner, Dec 14 2026): once per line per plan period.
Schedule::command('notices:reminders')->dailyAt('10:13')->name('notices-reminders')->withoutOverlapping();

// BSS autopay (owner, Dec 14 2026): main cards charged before plans expire, for accounts the BSS runs; renewals then pay from the wallet.
Schedule::command('autopay:run')->hourlyAt(7)->name('autopay-run')->withoutOverlapping();

// BSS lines (decision 33): prepaid plans expired unpaid go to the carrier's suspend plan; daily billing code safeguard (decision 32).
Schedule::command('lines:suspend-expired')->everyFifteenMinutes()->name('lines-suspend-expired')->withoutOverlapping();
Schedule::command('lines:check')->dailyAt('06:41')->name('lines-check')->withoutOverlapping();

// Telispire locks a password older than 30 days (owner, Dec 8 2026): changed on the 1st of every month; the daily run
// changes nothing unless the 1st was missed (last change 25+ days ago) or an earlier change needs finishing.
Schedule::command('telispire:rotate-password')->dailyAt('04:23')->name('telispire-rotate-password')->withoutOverlapping();

// Port-ins (owner, Dec 8 2026): open ports are checked at the carrier every 15 minutes; auto-cancel after 30 days.
Schedule::command('lines:check-ports')->everyFifteenMinutes()->name('lines-check-ports')->withoutOverlapping();

// Activation orders (docs/portal-activation-spec.md): unanswered activations and paid lines not finished, every minute.
Schedule::command('orders:watch')->everyMinute()->name('orders-watch')->withoutOverlapping(10);

// NetworkIP PINs for BSS-run PWG lines: created / re-linked to the number (owner, Dec 9 2026)
Schedule::command('ild:ensure')->everyFifteenMinutes()->name('ild-ensure')->withoutOverlapping();

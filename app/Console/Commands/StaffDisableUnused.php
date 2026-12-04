<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Staff\TrustedDevices;
use App\Support\Settings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Switches off staff accounts with no sign-in for "security.disable_unused_days" days (owner, Dec 4 2026: 60).
 * An account never used counts from when it was made. The last active admin is never switched off.
 * Runs daily from the schedule; --dry-run lists without changing anything.
 */
class StaffDisableUnused extends Command
{
    protected $signature = 'staff:disable-unused {--dry-run : list the accounts, change nothing}';

    protected $description = 'Switch off staff accounts unused for the number of days set in Settings → Security';

    public function handle(TrustedDevices $devices): int
    {
        $days = (int) Settings::get('security.disable_unused_days');
        if ($days <= 0) {
            $this->info('Switched off in Settings (0 days): nothing to do.');

            return self::SUCCESS;
        }

        $cutoff = now()->subDays($days);
        $unused = User::where('active', true)
            ->where(fn ($q) => $q->where('last_login_at', '<', $cutoff)
                ->orWhere(fn ($q) => $q->whereNull('last_login_at')->where('created_at', '<', $cutoff)))
            ->orderBy('id')->get();

        $activeAdmins = User::where('active', true)->where('role', 'admin')->count();
        foreach ($unused as $user) {
            $last = $user->last_login_at?->toDateString() ?? 'never (made '.$user->created_at->toDateString().')';
            if ($user->role === 'admin' && $activeAdmins <= 1) {
                $this->warn("{$user->email}: kept on, the last active admin (last sign-in {$last}).");

                continue;
            }
            if ($this->option('dry-run')) {
                $this->line("Would switch off {$user->email} ({$user->role}), last sign-in {$last}.");

                continue;
            }
            $user->forceFill(['active' => false])->save();
            $devices->forgetAll($user);
            if ($user->role === 'admin') {
                $activeAdmins--;
            }
            Log::warning('Staff account switched off: unused', ['email' => $user->email, 'last_login' => $last, 'days' => $days]);
            $this->line("Switched off {$user->email} ({$user->role}), last sign-in {$last}.");
        }
        if ($unused->isEmpty()) {
            $this->info("No account unused for {$days} days.");
        }

        return self::SUCCESS;
    }
}

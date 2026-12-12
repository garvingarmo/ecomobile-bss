<?php

namespace App\Console\Commands;

use App\Models\Line;
use App\Telgoo5\Bridge;
use App\Telgoo5\Mirror;
use App\Telgoo5\Unavailable;
use Illuminate\Console\Command;

/**
 * Fill in the copies of Telgoo5 customers from customer_info (owner, Dec 9 2026: after the file load, the accounts in
 * service get what the download lacks: plan expiry, wallet, IMEI, plan code, PIN when sent). One call after another
 * (Telgoo5 tokens are single-use), no pauses. Dry run (counts and Telgoo5's field names only) unless --apply.
 */
class Telgoo5Refresh extends Command
{
    protected $signature = 'telgoo5:refresh {--apply : save what Telgoo5 answers} {--autopay : also read Telgoo5\'s autopay of each line in service (check_autopay)} {--limit=0 : at most this many lines (0 = all)}'
        .' {--all : also past (deactivated) lines} {--older=60 : only lines not refreshed in the last N minutes}'
        .' {--per-minute=30 : this command\'s own pace of customer_info calls, under the limit (Telgoo5 alarms above 50 a minute per action)}';

    protected $description = 'Refresh the BSS copies of Telgoo5 lines from customer_info (lines in service by default)';

    public function handle(Bridge $bridge, Mirror $mirror): int
    {
        if (! $bridge->on()) {
            $this->error('The Telgoo5 bridge is off (Settings > Integrations > Telgoo5).');

            return self::FAILURE;
        }
        $apply = (bool) $this->option('apply');
        $q = Line::where('managed_by', 'telgoo5')
            // lines in service, and lines shown deactivated that Telgoo5 last listed in service (an old disconnection date read as an end)
            ->when(! $this->option('all'), fn ($w) => $w->where(fn ($x) => $x->whereNotIn('status', ['deactivated', 'failed'])
                ->orWhereIn('t5_data->account_status', ['Active', 'ACTIVE', 'active', 'Suspend', 'SUSPEND', 'Suspended', 'Dispatched', 'DISPATCHED'])))
            ->where(fn ($w) => $w->whereNull('t5_checked_at')->orWhere('t5_checked_at', '<', now()->subMinutes((int) $this->option('older'))))
            ->where(fn ($w) => $w->whereNotNull('t5_enrollment_id')->orWhereNotNull('msisdn'))
            ->orderBy('id');
        $total = (clone $q)->count();
        $limit = (int) $this->option('limit');
        $this->line(($apply ? 'REFRESHING' : 'DRY RUN (only the first answer is read; add --apply to refresh all)').": {$total} lines".($limit ? ", at most {$limit}" : '').'.');

        // its own pace, below the BSS-wide limit (App\Telgoo5\Client::pace), so pages and the API keep room
        $gap = 60 / max(1, min((int) config('services.telgoo5.per_minute', 45), (int) $this->option('per-minute')));
        $this->line('Pace: at most '.round(60 / $gap).' customer_info requests a minute (about '.round($total * $gap / 60).' minutes for '.$total.' lines).');
        $last = 0.0;
        $n = $ok = $missing = $failed = $autopayOn = 0;
        $fields = null;
        foreach ($q->lazyById(200) as $line) {
            if (($limit && $n >= $limit) || (! $apply && $n >= 1)) {
                break;
            }
            $n++;
            if (($wait = $last + $gap - microtime(true)) > 0) {
                (\App\Telgoo5\Client::$sleep ?? fn (float $s) => usleep((int) ($s * 1_000_000)))($wait);
            }
            $last = microtime(true);
            try {
                $d = $bridge->info($line->t5_enrollment_id ? ['enrollment_id' => $line->t5_enrollment_id] : ['mdn' => (string) $line->msisdn]);
            } catch (Unavailable $e) {
                $failed++;
                $this->warn('  Telgoo5 did not answer (line '.$line->id.'): '.mb_substr($e->getMessage(), 0, 120));

                continue;
            }
            if ($d === null) {
                $missing++;

                continue;
            }
            if ($fields === null) {
                $fields = array_keys($d);
                sort($fields);
                $this->line('Telgoo5 returns these fields (names only): '.implode(', ', $fields).'.');
                $this->line('PIN among them: '.(array_intersect($fields, ['pin', 'account_pin', 'customer_pin']) ? 'yes' : 'no').'.');
            }
            if (! $apply) {
                break;
            }
            try {
                $synced = $mirror->sync($d, 'telgoo5:refresh');
                $ok++;
                if ($this->option('autopay') && $synced->t5_enrollment_id && in_array($synced->status, ['active', 'suspended'], true)) {
                    try {
                        $a = $bridge->autopay($synced->t5_enrollment_id, 40, 120);
                        $synced->forceFill(['t5_data' => ['autopay' => $a] + (array) $synced->fresh()->t5_data])->saveQuietly();
                        $autopayOn += (int) $a['on'];
                    } catch (Unavailable $e) {
                        $this->warn('  autopay not read (enrollment '.$synced->t5_enrollment_id.'): '.mb_substr($e->getMessage(), 0, 120));
                    }
                }
            } catch (\Throwable $e) {
                $failed++;
                if ($failed <= 10) {
                    $this->warn('  not refreshed (enrollment '.($line->t5_enrollment_id ?? '?').'): '.mb_substr($e->getMessage(), 0, 160));
                }
            }
            if ($n % 250 === 0) {
                $this->line("  … {$n} of {$total} (".date('H:i:s').')');
            }
        }
        $this->info($apply ? "Refreshed {$ok}; not found in Telgoo5 {$missing}; failed {$failed}.".($this->option('autopay') ? " Autopay on: {$autopayOn}." : '') : 'Dry run done: nothing saved.');

        return self::SUCCESS;
    }
}

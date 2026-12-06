<?php

namespace App\Console\Commands;

use App\Models\Line;
use App\Models\SensitiveAccess;
use Illuminate\Console\Command;

/**
 * Read-only digest for the daily EcoMobile security alert (security standard, section 7): what happened on the BSS
 * in the last hours. Prints counts and short lines, never secrets. Exit code 1 when something needs a look.
 */
class SecurityDigest extends Command
{
    protected $signature = 'security:digest {--hours=24 : how far back} {--logs= : log folder (default storage/logs)}';

    protected $description = 'BSS items for the daily security alert (read-only)';

    /** Log messages worth a line in the alert => label. */
    private const LOG_ITEMS = [
        'Staff sign-in refused' => 'Refused staff sign-ins',
        'Turnstile refused' => 'Turnstile refusals',
        'Turnstile keys are not set' => 'Turnstile keys missing',
        'Turnstile check' => 'Turnstile could not be checked',
        'Staff account switched off' => 'Staff accounts switched off (unused)',
        'Settings changed' => 'Settings changed',
        'Carrier status changed' => 'Carrier status changed',
        'Carrier marked down' => 'Carrier marked down',
        'Carrier request unclear' => 'Carrier requests unclear',
        'Billing code not moved back' => 'URGENT billing code not moved back',
        'Line on suspend billing code' => 'URGENT line on suspend code',
    ];

    public function handle(): int
    {
        $hours = max(1, (int) $this->option('hours'));
        $since = now()->subHours($hours);
        $this->line("EcoMobile BSS: last {$hours} hours (since ".$since->format('Y-m-d H:i').')');

        $counts = array_fill_keys(array_values(self::LOG_ITEMS), 0);
        $examples = [];
        foreach (glob(rtrim($this->option('logs') ?: storage_path('logs'), '/').'/*.log') ?: [] as $file) {
            if (filemtime($file) < $since->getTimestamp()) {
                continue;
            }
            foreach (new \SplFileObject($file) as $row) {
                if (! preg_match('/^\[(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\] \w+\.(\w+): (.*)$/', (string) $row, $m) || $m[1] < $since->format('Y-m-d H:i:s')) {
                    continue;
                }
                foreach (self::LOG_ITEMS as $needle => $label) {
                    if (str_starts_with($m[3], $needle)) {
                        $counts[$label]++;
                        if (count($examples[$label] ?? []) < 3) {
                            $examples[$label][] = $m[1].' '.mb_substr(preg_replace('/"(password|secret|token|pin|puk\d?)":"[^"]*"/i', '"$1":"***"', $m[3]), 0, 160);
                        }
                        break;
                    }
                }
            }
        }

        $looks = SensitiveAccess::where('created_at', '>=', $since)->get();
        $urgent = Line::where('attention', 'like', 'Urgent%')->count();
        $attention = Line::whereNotNull('attention')->count();

        $rows = array_filter($counts) + [
            'Looks at SIM codes / PINs / full answers' => $looks->count(),
            'Lines with an URGENT note (now)' => $urgent,
            'Lines needing attention (now)' => $attention,
        ];
        foreach ($rows as $label => $n) {
            $this->line(sprintf('  %-44s %d', $label, $n));
            foreach ($examples[$label] ?? [] as $e) {
                $this->line('      '.$e);
            }
        }
        foreach ($looks->groupBy('by') as $by => $list) {
            $this->line('      looks by '.\Illuminate\Support\Str::before((string) $by, ' <').': '.$list->count().' ('.$list->pluck('what')->unique()->implode(', ').')');
        }

        // Needs a look: anything urgent, missing Turnstile keys, or 10+ refused sign-ins.
        $flag = $urgent > 0 || $counts['Refused staff sign-ins'] >= 10 || $counts['Turnstile keys missing'] > 0
            || $counts['URGENT billing code not moved back'] > 0 || $counts['URGENT line on suspend code'] > 0;

        $this->line($flag ? 'Needs a look.' : 'Nothing that needs a look.');

        return $flag ? self::FAILURE : self::SUCCESS;
    }
}

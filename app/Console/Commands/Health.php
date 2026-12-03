<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * READ-ONLY health check of the installation. Prints OK / PROBLEM per item, never a secret value.
 */
class Health extends Command
{
    protected $signature = 'bss:health';

    protected $description = 'READ-ONLY: check the database, Redis, cache, queue and aggregator settings';

    public function handle(): int
    {
        $problems = 0;
        $check = function (string $name, callable $test) use (&$problems) {
            try {
                $detail = $test();
                $this->line(sprintf('  OK       %-24s %s', $name, $detail));
            } catch (Throwable $e) {
                $problems++;
                $this->line(sprintf('  PROBLEM  %-24s %s', $name, mb_substr($e->getMessage(), 0, 160)));
            }
        };

        $this->line('EcoMobile BSS health (environment: '.app()->environment().', debug: '.(config('app.debug') ? 'ON' : 'off').')');

        $check('App key', function () {
            if (! config('app.key')) {
                throw new \RuntimeException('APP_KEY is empty: run php artisan key:generate');
            }

            return 'set';
        });
        $check('Database', function () {
            DB::select('select 1');

            return DB::connection()->getDriverName().' '.DB::connection()->getDatabaseName();
        });
        $check('Redis', fn () => 'ping '.(string) Redis::connection()->ping());
        $check('Cache ('.config('cache.default').')', function () {
            $key = 'bss-health-'.bin2hex(random_bytes(4));
            Cache::put($key, 'ok', 10);
            $ok = Cache::get($key) === 'ok';
            Cache::forget($key);
            if (! $ok) {
                throw new \RuntimeException('wrote a value but could not read it back');
            }

            return 'write / read';
        });
        $check('Queue', fn () => config('queue.default'));

        foreach (config('suppliers') as $code => $s) {
            $check("Supplier {$code}", function () use ($s) {
                if (($s['driver'] ?? 'fake') !== 'live') {
                    return 'fake (no calls out)';
                }
                $needed = array_intersect(['client_id', 'api_key', 'clec_id', 'username', 'token', 'pin'], array_keys($s));
                $missing = array_filter($needed, fn ($k) => empty($s[$k]));
                if ($missing) {
                    throw new \RuntimeException('live, but not set: '.implode(', ', $missing));
                }

                return 'live, login set';
            });
        }

        $this->line($problems ? "{$problems} problem(s)." : 'All OK.');

        return $problems ? self::FAILURE : self::SUCCESS;
    }
}

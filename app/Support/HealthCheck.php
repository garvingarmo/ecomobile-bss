<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * READ-ONLY checks of the installation, shared by `bss:health` and the staff site. Never returns a secret value.
 */
class HealthCheck
{
    /** @return list<array{name: string, ok: bool, detail: string}> */
    public function run(): array
    {
        $results = [];
        $check = function (string $name, callable $test) use (&$results) {
            try {
                $results[] = ['name' => $name, 'ok' => true, 'detail' => (string) $test()];
            } catch (Throwable $e) {
                $results[] = ['name' => $name, 'ok' => false, 'detail' => mb_substr($e->getMessage(), 0, 160)];
            }
        };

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

        return $results;
    }
}

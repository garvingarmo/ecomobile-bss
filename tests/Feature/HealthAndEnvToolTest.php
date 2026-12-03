<?php

namespace Tests\Feature;

use Tests\TestCase;

class HealthAndEnvToolTest extends TestCase
{
    public function test_env_set_writes_quoted_value_and_never_prints_it(): void
    {
        $dir = sys_get_temp_dir().'/envset-'.uniqid();
        mkdir("{$dir}/tools", 0777, true);
        copy(base_path('tools/env-set.php'), "{$dir}/tools/env-set.php");
        file_put_contents("{$dir}/.env", "APP_NAME=x\nDB_PASSWORD=\n");

        $run = function (string $key, string $input) use ($dir): array {
            $p = proc_open([PHP_BINARY, "{$dir}/tools/env-set.php", $key], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            fwrite($pipes[0], $input);
            fclose($pipes[0]);
            $out = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);

            return [proc_close($p), $out];
        };

        [$code, $out] = $run('DB_PASSWORD', "s3cr3t\$val&/x\n");
        $this->assertSame(0, $code);
        $this->assertSame("DB_PASSWORD set (13 characters)\n", $out);
        $this->assertStringNotContainsString('s3cr3t', $out);

        [$code] = $run('PWG_TOKEN', "\"quoted-token\"\n");
        $this->assertSame(0, $code);

        $this->assertSame("APP_NAME=x\nDB_PASSWORD='s3cr3t\$val&/x'\nPWG_TOKEN='quoted-token'\n", file_get_contents("{$dir}/.env"));

        [$code, $out] = $run('EMPTY', "\n");
        $this->assertSame(1, $code);
        $this->assertStringContainsString('no value', $out);

        [$code] = $run('bad key', "x\n");
        $this->assertSame(2, $code);
    }

    public function test_health_reports_problems_without_values(): void
    {
        config(['suppliers.pwg.driver' => 'live', 'suppliers.pwg.token' => null, 'suppliers.pwg.clec_id' => 'secret-clec']);

        $this->artisan('bss:health')
            ->expectsOutputToContain('App key')
            ->expectsOutputToContain('live, but not set: username, token, pin')
            ->doesntExpectOutputToContain('secret-clec')
            ->assertFailed();
    }
}

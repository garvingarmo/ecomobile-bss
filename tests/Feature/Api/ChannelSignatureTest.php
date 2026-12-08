<?php

namespace Tests\Feature\Api;

use App\Channels\Signature;
use App\Models\Channel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ChannelSignatureTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-secret-not-real';

    protected function setUp(): void
    {
        parent::setUp();
        Channel::create(['code' => 'portal', 'name' => 'Dealer portal', 'key_id' => 'bss_test', 'secret' => self::SECRET]);
    }

    /** @return array<string, string> */
    private function headers(string $method, string $path, string $body = '', ?int $time = null, string $secret = self::SECRET): array
    {
        $ts = (string) ($time ?? time());

        return [
            'X-Key-Id' => 'bss_test',
            'X-Timestamp' => $ts,
            'X-Signature' => Signature::make($secret, $ts, $method, $path, $body),
        ];
    }

    /** A GET with no body, as the portal sends it. */
    private function ping(string $uri, array $headers): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders($headers + ['Accept' => 'application/json'])->get($uri);
    }

    public function test_signed_request_gets_in(): void
    {
        $this->ping('/api/v1/ping', $this->headers('GET', '/api/v1/ping'))
            ->assertOk()
            ->assertJson(['ok' => true, 'channel' => 'portal']);

        $this->assertNotNull(Channel::first()->last_used_at);
    }

    public function test_query_string_is_part_of_the_signature(): void
    {
        $this->ping('/api/v1/ping?a=1', $this->headers('GET', '/api/v1/ping?a=1'))->assertOk();
        $this->ping('/api/v1/ping?a=2', $this->headers('GET', '/api/v1/ping?a=1'))->assertUnauthorized();
    }

    public function test_unsigned_request_is_refused(): void
    {
        $this->ping('/api/v1/ping', [])->assertUnauthorized()->assertJsonPath('error.code', 'unauthorized');
    }

    public function test_wrong_secret_is_refused(): void
    {
        $this->ping('/api/v1/ping', $this->headers('GET', '/api/v1/ping', secret: 'other'))->assertUnauthorized();
    }

    public function test_old_timestamp_is_refused(): void
    {
        $this->ping('/api/v1/ping', $this->headers('GET', '/api/v1/ping', time: time() - 600))->assertUnauthorized();
    }

    public function test_replayed_signature_is_refused(): void
    {
        $headers = $this->headers('GET', '/api/v1/ping');

        $this->ping('/api/v1/ping', $headers)->assertOk();
        $this->ping('/api/v1/ping', $headers)->assertUnauthorized();
    }

    public function test_inactive_channel_is_refused(): void
    {
        Channel::query()->update(['active' => false]);

        $this->ping('/api/v1/ping', $this->headers('GET', '/api/v1/ping'))->assertUnauthorized();
    }

    public function test_secret_is_stored_encrypted(): void
    {
        $raw = \DB::table('channels')->value('secret');

        $this->assertNotSame(self::SECRET, $raw);
        $this->assertSame(self::SECRET, Channel::first()->secret);
    }

    public function test_channel_create_writes_the_secret_to_a_private_file_and_never_prints_it(): void
    {
        $out = sys_get_temp_dir().'/bss-test-'.uniqid().'.secret';

        $this->artisan('channel:create', ['code' => 'myaccount', 'name' => 'My Account', '--out' => $out])
            ->assertSuccessful()
            ->doesntExpectOutputToContain('BSS_SECRET');

        $this->assertSame('600', substr(sprintf('%o', fileperms($out)), -3));
        $this->assertMatchesRegularExpression('/^BSS_KEY_ID=bss_\w+\nBSS_SECRET=\w{64}\n$/', file_get_contents($out));
        $this->assertSame(Channel::where('code', 'myaccount')->value('key_id'), substr(strtok(file_get_contents($out), "\n"), 11));
        unlink($out);
    }

    public function test_a_key_with_allowed_ips_is_refused_from_any_other_address(): void
    {
        Channel::first()->update(['allowed_ips' => ['203.0.113.10', '198.51.100.0/28']]);

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.55']);
        $this->ping('/api/v1/ping', $this->headers('GET', '/api/v1/ping'))->assertUnauthorized()
            ->assertJsonPath('error.message', 'This key is not allowed from this IP address.');

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10']);
        $this->ping('/api/v1/ping', $this->headers('GET', '/api/v1/ping', time: time() + 1))->assertOk();

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7']);   // inside the range
        $this->ping('/api/v1/ping', $this->headers('GET', '/api/v1/ping', time: time() + 2))->assertOk();
    }
}

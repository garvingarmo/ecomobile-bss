<?php

namespace Tests\Feature\Api;

use App\Channels\Signature;
use App\Models\Channel;
use App\Models\Sim;
use App\Models\SimBatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SimLookupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Channel::create(['code' => 'portal', 'name' => 'Dealer portal', 'key_id' => 'bss_test', 'secret' => 's']);
        $batch = SimBatch::create(['supplier' => '321', 'network' => 'tmo', 'type' => 'physical', 'reference' => 'A',
            'rows_in_file' => 1, 'rows_added' => 1, 'rows_skipped' => 0, 'imported_by' => 'test']);
        Sim::create(['iccid' => '8901260000000001236', 'supplier' => '321', 'network' => 'tmo', 'type' => 'physical',
            'sim_batch_id' => $batch->id]);
    }

    private function lookup(string $iccid): \Illuminate\Testing\TestResponse
    {
        $path = "/api/v1/sims/{$iccid}";
        $ts = (string) time();

        return $this->withHeaders([
            'Accept' => 'application/json', 'X-Key-Id' => 'bss_test', 'X-Timestamp' => $ts,
            'X-Signature' => Signature::make('s', $ts, 'GET', $path, ''),
        ])->get($path);
    }

    public function test_known_sim(): void
    {
        $this->lookup('8901260000000001236')->assertOk()
            ->assertJson(['found' => true, 'network' => 'tmo', 'type' => 'physical', 'usable' => true, 'handled_by' => 'bss'])
            ->assertJsonMissingPath('activation_code');
    }

    public function test_unknown_and_invalid(): void
    {
        $this->lookup('8901260000000009999')->assertNotFound()->assertJson(['found' => false, 'reason' => 'not_found']);
        $this->lookup('123456789012345678')->assertUnprocessable()->assertJson(['reason' => 'invalid']);
    }

    public function test_needs_a_signature(): void
    {
        $this->getJson('/api/v1/sims/8901260000000001236')->assertUnauthorized();
    }
}

<?php

namespace Tests\Feature\Inventory;

use App\Inventory\SimImporter;
use App\Models\SensitiveAccess;
use App\Models\Sim;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SimCodesTest extends TestCase
{
    use RefreshDatabase;

    private function import(string $content): void
    {
        $path = tempnam(sys_get_temp_dir(), 'sims').'.txt';
        file_put_contents($path, $content);
        (new SimImporter)->import($path, 'pwg', 'physical', 'PWG-1', 'Owner');
    }

    public function test_codes_from_the_file_are_stored_encrypted_and_never_in_lists(): void
    {
        $this->import("sku\timsi\tsim\tpin1\tpuk1\tpin2\tpuk2\nSKU1\t310260000000001\t8901260000000001236\t1111\t22223333\t4444\t55556666\n");

        $sim = Sim::sole();
        $this->assertSame(['1111', '22223333', '4444', '55556666'], [$sim->pin1, $sim->puk1, $sim->pin2, $sim->puk2]);
        $raw = json_encode(DB::table('sims')->get());
        foreach (['1111', '22223333', '4444', '55556666'] as $code) {
            $this->assertStringNotContainsString($code, $raw);
        }
        $this->assertArrayNotHasKey('puk1', $sim->toArray());
    }

    public function test_command_shows_codes_and_records_who_and_why(): void
    {
        $this->import("sim\tpuk1\tpuk2\n8901260000000001236\t22223333\t55556666\n");

        $this->artisan('sim:codes', ['iccid' => '8901260000000001236', '--by' => 'Ana', '--reason' => 'customer locked, ticket 12'])
            ->expectsOutputToContain('22223333')
            ->expectsOutputToContain('this access is recorded')
            ->assertSuccessful();

        $log = SensitiveAccess::sole();
        $this->assertSame(['sim', '…1236', 'sim_codes', 'Ana', 'customer locked, ticket 12', 'inventory'],
            [$log->subject_type, $log->subject_ref, $log->what, $log->by, $log->reason, $log->source]);
    }

    public function test_who_and_why_are_required(): void
    {
        $this->import("sim\tpuk1\n8901260000000001236\t22223333\n");

        $this->artisan('sim:codes', ['iccid' => '8901260000000001236'])->assertFailed();
        $this->assertSame(0, SensitiveAccess::count());
    }

    public function test_missing_codes_are_asked_live_and_saved(): void
    {
        $this->import("sim\n8901260000000001236\n");
        config(['suppliers.pwg' => ['driver' => 'live', 'network' => 'tmo', 'handled_by' => 'telgoo5',
            'base_url' => 'https://pwg.test/api/', 'clec_id' => '1', 'username' => 'u', 'token' => 't', 'pin' => 'p']]);
        Http::fake(['https://pwg.test/api/' => Http::response('<?xml version="1.0"?><wholeSaleApi xmlns="http://www.oss.vcarecorporation.com/oss"><response status="success"><SIM>8901260000000001236</SIM><PUK1>12345678</PUK1><PUK2>87654321</PUK2><ICCIDSTATUS>AVAILABLE</ICCIDSTATUS></response></wholeSaleApi>')]);

        $this->artisan('sim:codes', ['iccid' => '8901260000000001236', '--by' => 'Ana', '--reason' => 'customer locked'])
            ->expectsOutputToContain('from live')
            ->expectsOutputToContain('12345678')
            ->assertSuccessful();

        $this->assertSame('12345678', Sim::sole()->puk1);
        $this->assertSame('live', SensitiveAccess::sole()->source);
    }

    public function test_not_in_inventory_and_no_supplier_named(): void
    {
        $this->artisan('sim:codes', ['iccid' => '8901260000000009999', '--by' => 'Ana', '--reason' => 'checking a sim'])
            ->expectsOutputToContain('not in inventory')
            ->assertFailed();
    }
}

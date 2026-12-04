<?php

namespace Tests\Feature\Staff;

use App\Inventory\SimImporter;
use App\Models\SensitiveAccess;
use App\Models\Sim;
use App\Models\SupplierCall;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class PagesTest extends StaffTestCase
{
    private const PWG = 'https://pwg.test/api/';

    protected function setUp(): void
    {
        parent::setUp();
        config(['suppliers.pwg' => ['driver' => 'live', 'network' => 'tmo', 'handled_by' => 'telgoo5', 'base_url' => self::PWG,
            'clec_id' => '1', 'username' => 'u', 'token' => 't', 'pin' => 'p', 'query_retries' => 0]]);
        Http::fake([self::PWG => Http::response('<?xml version="1.0"?><wholeSaleApi xmlns="http://www.oss.vcarecorporation.com/oss"><response status="success"><SIM>8901260000000001236</SIM><ACTIVATIONELIGIBLE>TRUE</ACTIVATIONELIGIBLE><WFCEligible>TRUE</WFCEligible><PUK1>12345678</PUK1><PUK2>87654321</PUK2><ICCIDSTATUS>AVAILABLE</ICCIDSTATUS></response></wholeSaleApi>')]);
    }

    public function test_every_page_opens_for_an_admin(): void
    {
        $this->staff('admin');
        foreach (['/', '/health', '/sims/lookup', '/sims/codes', '/inventory', '/inventory/import', '/calls', '/password'] as $uri) {
            $this->get($uri)->assertOk();
        }
    }

    public function test_roles_limit_pages(): void
    {
        $this->staff('inventory');
        $this->get('/inventory/import')->assertOk();
        $this->get('/sims/codes')->assertForbidden();
        $this->get('/calls')->assertForbidden();

        $this->staff('csr');
        $this->get('/sims/codes')->assertOk();
        $this->get('/calls')->assertOk();
        $this->get('/inventory')->assertOk();
        $this->get('/inventory/import')->assertForbidden();
    }

    public function test_sim_lookup_shows_the_answer_but_not_the_codes(): void
    {
        $this->staff('csr');

        $this->post('/sims/lookup', ['iccid' => '8901260000000001236', 'supplier' => 'pwg'])
            ->assertOk()->assertSee('available')->assertSee('Activation eligible')->assertDontSee('12345678');
    }

    public function test_sim_codes_are_shown_and_the_look_is_recorded(): void
    {
        $this->staff('csr', ['name' => 'Ana']);

        $this->post('/sims/codes', ['iccid' => '8901260000000001236', 'supplier' => 'pwg', 'reason' => 'customer locked, ticket 9'])
            ->assertOk()->assertSee('12345678')->assertSee('recorded');

        $log = SensitiveAccess::sole();
        $this->assertSame(['sim_codes', 'customer locked, ticket 9', 'live'], [$log->what, $log->reason, $log->source]);
        $this->assertStringContainsString('Ana', $log->by);
    }

    public function test_sim_codes_need_a_reason(): void
    {
        $this->staff('csr');

        $this->post('/sims/codes', ['iccid' => '8901260000000001236', 'supplier' => 'pwg', 'reason' => ''])->assertSessionHasErrors('reason');
        $this->assertSame(0, SensitiveAccess::count());
    }

    public function test_call_log_masked_and_full_answer_only_for_admin_with_a_record(): void
    {
        $this->staff('csr');
        $this->post('/sims/lookup', ['iccid' => '8901260000000001236', 'supplier' => 'pwg']);
        $call = SupplierCall::sole();

        $this->get('/calls')->assertOk()->assertSee('QuerySIM');
        $this->get("/calls/{$call->id}")->assertOk()->assertDontSee('12345678')->assertDontSee('Show the full answer');
        $this->post("/calls/{$call->id}/full", ['reason' => 'checking'])->assertForbidden();

        $this->staff('admin');
        $this->get("/calls/{$call->id}")->assertSee('Show the full answer');
        $this->post("/calls/{$call->id}/full", ['reason' => 'dispute with aggregator'])->assertOk()->assertSee('12345678');
        $this->assertSame('full_answer', SensitiveAccess::sole()->what);
    }

    public function test_import_dry_run_then_apply_and_the_upload_is_deleted(): void
    {
        $this->staff('inventory');
        $file = UploadedFile::fake()->createWithContent('pwg.txt', "sku\timsi\tsim\tpin1\tpuk1\tpin2\tpuk2\nS1\t310260000000001\t8901260000000001236\t1111\t22223333\t4444\t55556666\n");

        $this->post('/inventory/import', ['file' => $file, 'supplier' => 'pwg', 'type' => 'physical'])
            ->assertOk()->assertSee('Dry run')->assertSee('would be added');
        $this->assertSame(0, Sim::count());
        $this->assertCount(1, Storage::disk('local')->files('imports'));

        $this->post('/inventory/import/apply', ['reference' => 'PWG-77'])->assertRedirect('/inventory');
        $this->assertSame(1, Sim::count());
        $this->assertSame('22223333', Sim::sole()->puk1);
        $this->assertSame('pwg.txt', Sim::sole()->batch->file_name);
        $this->assertCount(0, Storage::disk('local')->files('imports'));

        $this->get('/inventory?q=8901260000000001236')->assertOk()->assertSee('PWG-77')->assertDontSee('22223333');
    }

    public function test_import_cancel_deletes_the_upload(): void
    {
        $this->staff('inventory');
        $this->post('/inventory/import', ['file' => UploadedFile::fake()->createWithContent('a.csv', "ICCID\n8901260000000001236\n"),
            'supplier' => 'pwg', 'type' => 'physical']);

        $this->post('/inventory/import/cancel')->assertRedirect('/inventory/import');
        $this->assertCount(0, Storage::disk('local')->files('imports'));
        $this->assertSame(0, Sim::count());
    }

    public function test_home_and_health_show_checks(): void
    {
        $this->staff('csr');
        $this->get('/')->assertOk()->assertSee('SIMs in inventory');
        $this->get('/health')->assertOk()->assertSee('Database');
    }
}

<?php

namespace Tests\Feature\Inventory;

use App\Inventory\SimImporter;
use App\Models\Sim;
use App\Models\SimBatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

class SimImportTest extends TestCase
{
    use RefreshDatabase;

    private function csv(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'sims').'.csv';
        file_put_contents($path, $content);

        return $path;
    }

    public function test_dry_run_changes_nothing_and_reports(): void
    {
        $file = $this->csv("ICCID,PUK1,Ki\n8901260000000001236,12345678,SECRETKI\nnot-a-sim,1,2\n8901260000000001236,1,2\n890126000000000124,1,2\n");

        $report = (new SimImporter)->check($file, '321', 'physical');

        $this->assertSame(4, $report->rowsInFile);
        $this->assertSame(['8901260000000001236', '890126000000000124'], array_map('strval', array_keys($report->toAdd)));
        $this->assertSame([3], $report->invalid);
        $this->assertSame([4], $report->duplicateInFile);
        $this->assertFalse($report->applied);
        $this->assertSame(0, Sim::count());
    }

    public function test_apply_adds_sims_with_supplier_network_and_batch_and_never_stores_ki_or_opc(): void
    {
        $file = $this->csv("\xEF\xBB\xBFICCID,PUK1,Ki\n8901260000000001236,12345678,SECRETKI\n");

        $report = (new SimImporter)->import($file, '321', 'physical', 'PO-1001', 'Owner');

        $sim = Sim::sole();
        $this->assertTrue($report->applied);
        $this->assertSame('8901260000000001236', $sim->iccid);
        $this->assertSame('321', $sim->supplier);
        $this->assertSame('tmo', $sim->network);
        $this->assertSame('physical', $sim->type);
        $this->assertSame('in_stock', $sim->status->value);
        $batch = SimBatch::sole();
        $this->assertSame('PO-1001', $batch->reference);
        $this->assertSame(1, $batch->rows_added);
        $this->assertStringNotContainsString('SECRETKI', json_encode(DB::table('sims')->get()));
        $this->assertStringNotContainsString('SECRETOPC', json_encode(DB::table('sims')->get()));
    }

    public function test_sims_already_in_inventory_are_skipped_in_any_iccid_form(): void
    {
        (new SimImporter)->import($this->csv("ICCID\n8901260000000001236\n"), '321', 'physical', 'A', 'Owner');

        // Same SIM written without its check digit, from another file.
        $report = (new SimImporter)->import($this->csv("ICCID\n890126000000000123\n8901260000000001244\n"), 'pwg', 'physical', 'B', 'Owner');

        $this->assertSame(['890126000000000123'], $report->alreadyInInventory);
        $this->assertSame(2, Sim::count());
        $this->assertSame('pwg', Sim::where('iccid', '8901260000000001244')->value('supplier'));
    }

    public function test_pwg_layout_tab_separated_keeps_sku_imsi_and_codes_encrypted(): void
    {
        $file = $this->csv("sku\timsi\tsim\tpin1\tpuk1\tpin2\tpuk2\n"
            ."TMO-TRIPLE\t310260000000001\t8901260000000001236\t1111\t22223333\t4444\t55556666\n");

        $report = (new SimImporter)->import($file, 'pwg', 'physical', 'PWG-1', 'Owner');

        $this->assertSame(['iccid' => 'sim', 'sku' => 'sku', 'imsi' => 'imsi', 'pin1' => 'pin1', 'puk1' => 'puk1',
            'pin2' => 'pin2', 'puk2' => 'puk2'], array_filter($report->columns));
        $sim = Sim::sole();
        $this->assertSame('8901260000000001236', $sim->iccid);
        $this->assertSame('TMO-TRIPLE', $sim->sku);
        $this->assertSame('310260000000001', $sim->imsi);
        $this->assertSame('22223333', $sim->puk1);
        $stored = json_encode(DB::table('sims')->get());
        foreach (['1111', '22223333', '4444', '55556666'] as $secret) {
            $this->assertStringNotContainsString($secret, $stored);
        }
    }

    public function test_esim_file_with_activation_code_column_stores_it_encrypted(): void
    {
        $file = $this->csv("ICCID,Activation Code\n8901260000000001236,LPA:1\$smdp.example\$ABC-123\n8901260000000001244,\n");

        $report = (new SimImporter)->import($file, '321', 'esim', 'E-1', 'Owner');

        $this->assertSame([3], $report->missingCode);
        $sim = Sim::sole();
        $this->assertSame('LPA:1$smdp.example$ABC-123', $sim->activation_code);
        $this->assertStringNotContainsString('ABC-123', (string) DB::table('sims')->value('activation_code'));
    }

    public function test_esim_file_with_smdp_and_matching_id_builds_the_code(): void
    {
        $file = $this->csv("iccid,SM-DP+ Address,Matching ID\n8901260000000001236,smdp.example,XYZ-9\n");

        (new SimImporter)->import($file, '321', 'esim', 'E-2', 'Owner');

        $this->assertSame('LPA:1$smdp.example$XYZ-9', Sim::sole()->activation_code);
    }

    public function test_named_columns_and_clear_errors(): void
    {
        $file = $this->csv("Serial Number,Other\n8901260000000001236,x\n");

        $this->assertSame(1, count((new SimImporter)->check($file, '321', 'physical', ['iccid' => 'Serial Number'])->toAdd));

        $this->expectException(InvalidArgumentException::class);
        (new SimImporter)->check($this->csv("Foo,Bar\n1,2\n"), '321', 'physical');
    }

    public function test_unknown_supplier_or_type_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new SimImporter)->check($this->csv("ICCID\n8901260000000001236\n"), 'nope', 'physical');
    }

    public function test_command_is_a_dry_run_without_apply(): void
    {
        $file = $this->csv("ICCID\n8901260000000001236\n");

        $this->artisan('sims:import', ['file' => $file, '--supplier' => '321', '--type' => 'physical'])
            ->expectsOutputToContain('DRY RUN')
            ->assertSuccessful();
        $this->assertSame(0, Sim::count());

        $this->artisan('sims:import', ['file' => $file, '--supplier' => '321', '--type' => 'physical', '--apply' => true])
            ->expectsOutputToContain('--reference and --by are required')
            ->assertFailed();

        $this->artisan('sims:import', ['file' => $file, '--supplier' => '321', '--type' => 'physical', '--apply' => true,
            '--reference' => 'PO-1', '--by' => 'Owner'])
            ->expectsOutputToContain('APPLIED')
            ->assertSuccessful();
        $this->assertSame(1, Sim::count());
    }
}

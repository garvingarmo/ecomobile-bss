<?php

namespace Tests\Feature\Inventory;

use App\Inventory\SimInventory;
use App\Inventory\SimStatus;
use App\Models\Sim;
use App\Models\SimBatch;
use App\Models\SimEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SimInventoryTest extends TestCase
{
    use RefreshDatabase;

    private SimInventory $inventory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->inventory = new SimInventory;
    }

    private function sim(string $iccid, string $supplier = '321', string $type = 'physical', SimStatus $status = SimStatus::InStock): Sim
    {
        $batch = SimBatch::firstOrCreate(['reference' => "{$supplier}-{$type}"], [
            'supplier' => $supplier, 'network' => config("suppliers.{$supplier}.network"), 'type' => $type,
            'rows_in_file' => 0, 'rows_added' => 0, 'rows_skipped' => 0, 'imported_by' => 'test',
        ]);

        return Sim::create([
            'iccid' => $iccid, 'supplier' => $supplier, 'network' => config("suppliers.{$supplier}.network"),
            'type' => $type, 'sim_batch_id' => $batch->id, 'status' => $status,
            'activation_code' => $type === 'esim' ? "LPA:1\$smdp\${$iccid}" : null,
        ]);
    }

    public function test_lookup_routes_by_supplier(): void
    {
        $this->sim('8901260000000001236', '321');
        $this->sim('8901260000000001244', 'pwg');

        $this->assertSame(['found' => true, 'iccid' => '8901260000000001236', 'network' => 'tmo', 'type' => 'physical',
            'status' => 'in_stock', 'usable' => true, 'supplier' => '321', 'handled_by' => 'bss'],
            $this->inventory->lookup('8901260000000001236'));

        $this->assertSame('current', $this->inventory->lookup('8901260000000001244')['handled_by']);

        // Found when the dealer types it without the check digit.
        $this->assertTrue($this->inventory->lookup('890126000000000123')['found']);

        $this->assertSame(['found' => false, 'reason' => 'not_found'], $this->inventory->lookup('8901260000000009999'));
        $this->assertSame(['found' => false, 'reason' => 'invalid'], $this->inventory->lookup('12345'));
    }

    public function test_reserve_then_used(): void
    {
        $this->sim('8901260000000001236');

        $r = $this->inventory->reserve('8901260000000001236', 'order-1', 'test');
        $this->assertTrue($r->ok);
        $this->assertSame(SimStatus::Reserved, $r->sim->status);
        $this->assertFalse($this->inventory->lookup('8901260000000001236')['usable']);

        // Nobody else can take it.
        $again = $this->inventory->reserve('8901260000000001236', 'order-2', 'test');
        $this->assertFalse($again->ok);
        $this->assertSame('not_available', $again->reason);

        $this->assertTrue($this->inventory->markUsed($r->reservation, 'line-1', 'test'));
        $sim = Sim::sole();
        $this->assertSame(SimStatus::Used, $sim->status);
        $this->assertSame('line-1', $sim->used_by);

        // A used reservation cannot be released afterwards.
        $this->assertFalse($this->inventory->release($r->reservation, 'late', 'test'));
        $this->assertSame(['reserved', 'used'], SimEvent::orderBy('id')->pluck('to_status')->all());
    }

    public function test_release_puts_it_back_and_check_takes_it_out(): void
    {
        $this->sim('8901260000000001236');
        $this->sim('8901260000000001244');

        $a = $this->inventory->reserve('8901260000000001236', 'order-1', 'test');
        $this->assertTrue($this->inventory->release($a->reservation, 'customer gave up', 'test'));
        $this->assertSame(SimStatus::InStock, Sim::where('iccid', '8901260000000001236')->value('status'));

        $b = $this->inventory->reserve('8901260000000001244', 'order-2', 'test');
        $this->assertTrue($this->inventory->markCheck($b->reservation, 'aggregator refused: SIM-001', 'test'));
        $this->assertSame(SimStatus::Check, Sim::where('iccid', '8901260000000001244')->value('status'));
        $this->assertFalse($this->inventory->reserve('8901260000000001244', 'order-3', 'test')->ok);

        // Staff decide it is fine after all.
        $this->assertTrue($this->inventory->restock('8901260000000001244', 'checked with aggregator', 'staff'));
        $this->assertTrue($this->inventory->reserve('8901260000000001244', 'order-4', 'test')->ok);
    }

    public function test_a_wrong_token_moves_nothing(): void
    {
        $this->sim('8901260000000001236');
        $this->inventory->reserve('8901260000000001236', 'order-1', 'test');

        $this->assertFalse($this->inventory->markUsed('00000000-0000-0000-0000-000000000000', 'line', 'test'));
        $this->assertSame(SimStatus::Reserved, Sim::sole()->status);
    }

    public function test_next_esim_comes_from_the_right_supplier_and_the_pool_runs_out(): void
    {
        $this->sim('8901260000000001236', '321', 'esim');
        $this->sim('8901260000000001244', 'pwg', 'esim');
        $this->sim('8901260000000001251', '321', 'physical');

        $first = $this->inventory->reserveNextEsim('321', 'order-1', 'test');
        $this->assertTrue($first->ok);
        $this->assertSame('8901260000000001236', $first->sim->iccid);
        $this->assertSame('LPA:1$smdp$8901260000000001236', $first->sim->activation_code);

        $second = $this->inventory->reserveNextEsim('321', 'order-2', 'test');
        $this->assertFalse($second->ok);
        $this->assertSame('pool_empty', $second->reason);
    }

    public function test_many_orders_never_get_the_same_esim(): void
    {
        foreach (range(1, 20) as $i) {
            $this->sim('89012600000000'.str_pad((string) $i, 5, '0', STR_PAD_LEFT), '321', 'esim');
        }

        $taken = [];
        foreach (range(1, 25) as $i) {
            $r = $this->inventory->reserveNextEsim('321', "order-{$i}", 'test');
            if ($r->ok) {
                $taken[] = $r->sim->iccid;
            }
        }

        $this->assertCount(20, $taken);
        $this->assertCount(20, array_unique($taken));
        $this->assertSame(20, Sim::where('status', SimStatus::Reserved)->count());
    }

    public function test_void_only_from_stock_or_check(): void
    {
        $this->sim('8901260000000001236');
        $this->sim('8901260000000001244', status: SimStatus::Used);

        $this->assertTrue($this->inventory->void('8901260000000001236', 'damaged', 'staff'));
        $this->assertFalse($this->inventory->void('8901260000000001244', 'oops', 'staff'));
        $this->assertSame(SimStatus::Used, Sim::where('iccid', '8901260000000001244')->value('status'));
    }
}

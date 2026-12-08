<?php

namespace Tests\Feature\Lines;

use App\Inventory\SimStatus;
use App\Models\Carrier;
use App\Models\CarrierFunction;
use App\Models\Line;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Plan;
use App\Models\SensitiveAccess;
use App\Models\Sim;
use App\Models\SimBatch;
use App\Orders\OrderService;
use App\Suppliers\Fake\FakeSupplier;
use Tests\Feature\Staff\StaffTestCase;

/** Step 4: the eSIM QR (printable), from the activation code in inventory; every look logged. */
class EsimQrTest extends StaffTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        FakeSupplier::reset();
        OrderService::$gateWait = 0;
        $this->artisan('carriers:setup', ['--apply' => true]);
        $this->artisan('billing-codes:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-billing-codes.json'), '--apply' => true]);
        $this->artisan('carrier-plans:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-plans.json'), '--apply' => true]);
        $this->artisan('plans:load', ['file' => base_path('database/data/ecomobile-plans.json'), '--apply' => true]);
        CarrierFunction::where('carrier_id', Carrier::where('code', 'pwg')->value('id'))->whereIn('function', ['activate', 'sim_status'])->update(['enabled' => true]);
        $batch = SimBatch::create(['supplier' => 'pwg', 'network' => 'tmo', 'type' => 'esim', 'reference' => 'e1', 'rows_in_file' => 1, 'rows_added' => 1, 'rows_skipped' => 0, 'imported_by' => 'test']);
        Sim::create(['iccid' => '8901260000000007777', 'supplier' => 'pwg', 'network' => 'tmo', 'type' => 'esim', 'sim_batch_id' => $batch->id,
            'status' => SimStatus::InStock, 'activation_code' => 'LPA:1$smdp.example.test$K2-ABCD-1234']);
        $this->staff('admin');
        $this->post('/activation', ['first_name' => 'Maria', 'last_name' => 'Lopez', 'phone' => '3055550142', 'email' => 'm@example.test',
            'address1' => '1 Main St', 'city' => 'Miami', 'state' => 'FL', 'zip' => '33101',
            'lines' => [['carrier' => 'pwg', 'plan' => Plan::where('code', 'ECO-1GB')->value('id'), 'esim' => '1', 'imei' => '356938035643809', 'type' => 'new', 'wifi_calling' => '1']]]);
    }

    protected function tearDown(): void
    {
        OrderService::$gateWait = 75;
        parent::tearDown();
    }

    public function test_the_order_page_offers_the_qr_and_it_is_logged(): void
    {
        $order = Order::sole();
        $line = Line::sole();
        $this->get("/orders/{$order->id}")->assertSee('eSIM QR');
        $this->assertSame(0, SensitiveAccess::count());

        $page = $this->post("/lines/{$line->id}/esim", ['reason' => 'Activation order #'.$order->id])->assertOk()
            ->assertSee('<svg', false)->assertSee('smdp.example.test')->assertSee('K2-ABCD-1234')->assertSee('8901260000000007777')->assertSee('Print');
        $this->assertStringContainsString('no-store', $page->headers->get('Cache-Control'));
        $log = SensitiveAccess::sole();
        $this->assertSame(['esim_qr', '…7777', 'Activation order #'.$order->id], [$log->what, $log->subject_ref, $log->reason]);
    }

    public function test_the_line_page_asks_why(): void
    {
        $line = Line::sole();
        $this->get("/lines/{$line->id}")->assertSee('Show eSIM QR');
        $this->post("/lines/{$line->id}/esim", ['reason' => 'x'])->assertSessionHasErrors('line');
        $this->assertSame(0, SensitiveAccess::count());

        $this->staff('csr');
        $this->post("/lines/{$line->id}/esim", ['reason' => 'customer reinstalling'])->assertOk();
        $this->assertSame(1, SensitiveAccess::count());
    }

    public function test_a_physical_sim_has_no_qr(): void
    {
        $this->post('/activation', ['first_name' => 'John', 'last_name' => 'Smith', 'phone' => '3055550143', 'email' => 'j@example.test',
            'address1' => '1 Main St', 'city' => 'Miami', 'state' => 'FL', 'zip' => '33101',
            'lines' => [['carrier' => 'pwg', 'plan' => Plan::where('code', 'ECO-1GB')->value('id'), 'esim' => '0', 'iccid' => '8901260000000001236', 'type' => 'new']]]);
        $line = Line::where('iccid', '8901260000000001236')->sole();
        $this->get("/lines/{$line->id}")->assertDontSee('Show eSIM QR');
        $this->post("/lines/{$line->id}/esim", ['reason' => 'customer asking'])->assertSessionHasErrors('line');
    }
}

<?php

namespace Tests\Feature\Lines;

use App\Models\Carrier;
use App\Models\CarrierFunction;
use App\Models\Line;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Plan;
use App\Orders\OrderService;
use App\Suppliers\Fake\FakeSupplier;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Staff\StaffTestCase;

/** Step 3: the Order queue, saved orders (resume, cancel) and Release SIM hold. */
class OrderQueueTest extends StaffTestCase
{
    private array $customer = ['first_name' => 'Maria', 'last_name' => 'Lopez', 'phone' => '(305) 555-0142', 'email' => 'maria@example.test',
        'address1' => '1 Main St', 'city' => 'Miami', 'state' => 'FL', 'zip' => '33101'];

    protected function setUp(): void
    {
        parent::setUp();
        FakeSupplier::reset();
        OrderService::$gateWait = 0;
        $this->artisan('carriers:setup', ['--apply' => true]);
        $this->artisan('billing-codes:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-billing-codes.json'), '--apply' => true]);
        $this->artisan('carrier-plans:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-plans.json'), '--apply' => true]);
        $this->artisan('plans:load', ['file' => base_path('database/data/ecomobile-plans.json'), '--apply' => true]);
        CarrierFunction::where('carrier_id', Carrier::where('code', 'pwg')->value('id'))->whereIn('function', ['activate', 'port_in', 'sim_status', 'restore', 'change_plan', 'billing_code'])->update(['enabled' => true]);
        $this->staff('admin');
    }

    protected function tearDown(): void
    {
        FakeSupplier::reset();
        OrderService::$gateWait = 75;
        parent::tearDown();
    }

    private function lines(string $iccid, array $port = []): array
    {
        return [array_replace_recursive(['carrier' => 'pwg', 'plan' => Plan::where('code', 'ECO-1GB')->value('id'), 'esim' => '0', 'iccid' => $iccid, 'type' => 'new', 'wifi_calling' => '1'], $port)];
    }

    public function test_save_resume_and_activate_a_saved_order_without_keeping_port_pins(): void
    {
        $this->post('/activation', $this->customer + ['action' => 'save', 'lines' => $this->lines('8901260000000001236',
            ['type' => 'port', 'port' => ['number' => '3055550123', 'account' => '998877', 'pin' => '4321', 'same' => '1']])])
            ->assertRedirect(route('staff.orders.queue'))->assertSessionHas('ok');
        $draft = Order::sole();
        $this->assertSame(['saved', 'new', 0], [$draft->status, $draft->kind, OrderLine::count()]);
        $this->assertSame('', $draft->draft['lines'][0]['port']['pin']);
        $this->assertStringNotContainsString('4321', (string) DB::table('orders')->value('draft'));
        $this->assertStringNotContainsString('998877', (string) DB::table('orders')->value('draft'));   // encrypted

        $this->get('/orders')->assertOk()->assertSee('Q-'.$draft->id)->assertSee('Saved (1)')->assertSee('Resume');
        $this->get('/orders?q=Lopez')->assertSee('Q-'.$draft->id);
        $this->get('/orders?q=nobody')->assertSee('No orders match');
        $this->get('/activation?resume='.$draft->id)->assertOk()->assertSee('Resumed saved order Q-'.$draft->id)
            ->assertSee('value="3055550123"', false)->assertSee('value="Maria"', false)->assertDontSee('4321');

        // Activate it as a new-number line: the saved order becomes the real order.
        $this->post('/activation', $this->customer + ['resume' => $draft->id, 'lines' => $this->lines('8901260000000001236')])->assertRedirect();
        $this->assertNull(Order::find($draft->id));
        $this->assertSame('done', Order::sole()->status);
        $this->get('/orders')->assertSee('Completed (1)')->assertSee('#'.Order::sole()->id);
    }

    public function test_cancel_a_saved_order(): void
    {
        $this->post('/activation', $this->customer + ['action' => 'save', 'lines' => $this->lines('8901260000000001236')]);
        $draft = Order::sole();
        $this->post("/orders/{$draft->id}/cancel")->assertSessionHas('ok');
        $this->assertSame('cancelled', $draft->fresh()->status);
        $this->get('/orders?status=cancelled')->assertSee('Q-'.$draft->id)->assertDontSee('Resume');
        $this->post("/orders/{$draft->id}/cancel")->assertNotFound();
    }

    public function test_release_sim_hold_frees_a_sim_that_was_not_activated(): void
    {
        FakeSupplier::$noAnswer = ['8901260000000001236'];
        $this->post('/activation', $this->customer + ['lines' => $this->lines('8901260000000001236')]);
        $order = Order::sole();
        $ol = OrderLine::sole();
        $this->get("/orders/{$order->id}")->assertSee('Release SIM hold')->assertSee('Check now');

        $this->post("/orders/{$order->id}/lines/{$ol->id}/release")->assertSessionHas('ok');
        $this->assertSame(['failed', null], [$ol->fresh()->status, $ol->fresh()->lock_key]);
        $this->assertSame('failed', Line::sole()->status);

        // The SIM can be used again.
        FakeSupplier::$noAnswer = [];
        $this->post('/activation', $this->customer + ['lines' => $this->lines('8901260000000001236')]);
        $this->assertSame('done', Order::latest('id')->first()->status);
    }

    public function test_release_keeps_a_line_that_was_activated(): void
    {
        FakeSupplier::$noAnswer = ['8901260000000001236'];
        $this->post('/activation', $this->customer + ['lines' => $this->lines('8901260000000001236')]);
        FakeSupplier::$simStatus['8901260000000001236'] = 'INUSE';
        $ol = OrderLine::sole();
        $this->post('/orders/'.Order::sole()->id."/lines/{$ol->id}/release")->assertSessionHas('ok');
        $this->assertSame('waiting', $ol->fresh()->status);
        $this->assertSame('pending_payment', Line::sole()->status);   // activated, held at the carrier until it is started
    }

    public function test_csr_cannot_see_the_queue(): void
    {
        $this->staff('csr');
        $this->get('/orders')->assertForbidden();
    }
}

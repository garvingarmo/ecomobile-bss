<?php

namespace Tests\Feature\Lines;

use App\Models\Carrier;
use App\Models\CarrierFunction;
use App\Models\Customer;
use App\Models\Line;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Plan;
use App\Orders\OrderService;
use App\Suppliers\Fake\FakeSupplier;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Staff\StaffTestCase;

/** Step 2: the order engine (gate, no-answer re-checks, waiting lines, alert, give up). */
class OrderWatchTest extends StaffTestCase
{
    private array $customer = ['first_name' => 'Maria', 'last_name' => 'Lopez', 'phone' => '(305) 555-0142', 'email' => 'maria@example.test',
        'address1' => '1 Main St', 'city' => 'Miami', 'state' => 'FL', 'zip' => '33101'];

    private Carrier $pwg;

    protected function setUp(): void
    {
        parent::setUp();
        FakeSupplier::reset();
        OrderService::$gateWait = 0;
        $this->artisan('carriers:setup', ['--apply' => true]);
        $this->artisan('billing-codes:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-billing-codes.json'), '--apply' => true]);
        $this->artisan('carrier-plans:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-plans.json'), '--apply' => true]);
        $this->artisan('plans:load', ['file' => base_path('database/data/ecomobile-plans.json'), '--apply' => true]);
        $this->pwg = Carrier::where('code', 'pwg')->sole();
        CarrierFunction::where('carrier_id', $this->pwg->id)->whereIn('function', ['activate', 'port_in', 'sim_status', 'billing_code', 'change_plan', 'renew_plan', 'restore'])->update(['enabled' => true]);
        $this->staff('admin');
    }

    protected function tearDown(): void
    {
        FakeSupplier::reset();
        OrderService::$gateWait = 75;
        parent::tearDown();
    }

    private function order(string $iccid, array $extra = []): void
    {
        $this->post('/activation', array_merge($this->customer + ['paid' => '1', 'lines' => [['carrier' => 'pwg', 'plan' => Plan::where('code', 'ECO-1GB')->value('id'),
            'esim' => '0', 'iccid' => $iccid, 'type' => 'new', 'wifi_calling' => '1']]], $extra));
    }

    public function test_no_answer_then_found_in_use_then_number_entered(): void
    {
        FakeSupplier::$noAnswer = ['8901260000000001236'];
        $this->order('8901260000000001236');
        $ol = OrderLine::sole();
        $this->assertSame(['checking', 'processing'], [$ol->status, Order::sole()->status]);
        $this->assertNotNull($ol->next_check_at);
        $this->assertSame('8901260000000001236', $ol->lock_key);   // SIM stays held

        // Still free within the window: keep checking.
        $this->travel(2)->minutes();
        $this->artisan('orders:watch')->expectsOutputToContain('Checked 1: 0 activated');
        $this->assertSame('checking', $ol->fresh()->status);

        // The SIM is in use at the carrier: it was activated; the number is unknown.
        FakeSupplier::$simStatus['8901260000000001236'] = 'INUSE';
        $this->travel(2)->minutes();
        $this->artisan('orders:watch')->expectsOutputToContain('1 activated');
        $line = Line::sole();
        $this->assertSame(['pending_payment', null], [$line->status, $line->msisdn]);   // held until started (number needed first)
        $this->assertSame('waiting', $ol->fresh()->status);
        $this->assertStringContainsString('enter the number', $ol->fresh()->message);
        $this->assertSame('active', Customer::sole()->status);

        // Staff enter the number; the next check finishes the order line.
        $this->post("/lines/{$line->id}/number", ['msisdn' => '3055550777'])->assertSessionHas('ok');
        $this->post('/orders/'.Order::sole()->id.'/lines/'.$ol->id.'/check')->assertSessionHas('ok');
        $this->assertSame(['active', '3055550777', 'done'], [$ol->fresh()->status, $ol->fresh()->msisdn, Order::sole()->status]);
    }

    public function test_no_answer_and_still_free_after_the_window_is_not_activated(): void
    {
        FakeSupplier::$noAnswer = ['8901260000000001236'];
        $this->order('8901260000000001236');
        $this->travel(16)->minutes();
        $this->artisan('orders:watch')->expectsOutputToContain('1 not activated');
        $ol = OrderLine::sole();
        $this->assertSame(['failed', null], [$ol->status, $ol->lock_key]);
        $this->assertSame('failed', Line::sole()->status);
        $this->assertSame('failed', Order::sole()->status);
    }

    public function test_one_order_at_a_time(): void
    {
        $held = Cache::lock('activation-gate', 600);
        $this->assertTrue($held->get());
        $this->from('/activation')->post('/activation', $this->customer + ['lines' => [['carrier' => 'pwg', 'plan' => Plan::where('code', 'ECO-1GB')->value('id'),
            'esim' => '0', 'iccid' => '8901260000000001236', 'type' => 'new']]])->assertSessionHasErrors('order');
        $this->assertStringContainsString('Many activations are being sent right now', session('errors')->first('order'));
        $this->assertSame([0, 0, 0], [Order::count(), Line::count(), Customer::count()]);
        $held->release();

        $this->order('8901260000000001236');
        $this->assertSame('done', Order::sole()->status);
    }

    public function test_a_paid_line_whose_top_up_failed_is_retried(): void
    {
        $this->pwg->update(['settings' => ['activation_plan' => '999', 'suspend_plan' => '888'] + ($this->pwg->settings ?? [])]);
        FakeSupplier::$refusePlans = true;
        $this->order('8901260000000001236');
        $ol = OrderLine::sole();
        $this->assertSame(['waiting', 'waiting'], [$ol->status, Order::sole()->status]);
        $this->assertSame('pending_payment', Line::sole()->status);
        $this->assertStringContainsString('The order keeps trying', $ol->message);

        $this->travel(2)->minutes();
        $this->artisan('orders:watch');
        $this->assertSame('waiting', $ol->fresh()->status);

        FakeSupplier::$refusePlans = false;
        $this->travel(2)->minutes();
        $this->artisan('orders:watch')->expectsOutputToContain('1 activated');
        $this->assertSame(['active', 'done'], [$ol->fresh()->status, Order::sole()->status]);
        $this->assertSame('active', Line::sole()->status);
        $this->assertNotNull(Line::sole()->paid_through);
    }

    public function test_alert_then_give_up(): void
    {
        $this->pwg->update(['settings' => ['activation_plan' => '999', 'suspend_plan' => '888'] + ($this->pwg->settings ?? [])]);
        FakeSupplier::$refusePlans = true;
        $this->order('8901260000000001236');
        $ol = OrderLine::sole();

        $this->travel(61)->minutes();
        $this->artisan('orders:watch')->expectsOutputToContain('1 flagged');
        $this->assertNotNull($ol->fresh()->alerted_at);

        $this->travel(72)->hours();
        $this->artisan('orders:watch')->expectsOutputToContain('1 given up');
        $this->assertSame(['cancelled', null, null], [$ol->fresh()->status, $ol->fresh()->lock_key, $ol->fresh()->next_check_at]);
        $this->assertStringStartsWith('Urgent', Line::sole()->attention);
        $this->assertSame('failed', Order::sole()->status);
    }

    public function test_unpaid_orders_are_not_retried(): void
    {
        $this->pwg->update(['settings' => ['activation_plan' => '999', 'suspend_plan' => '888'] + ($this->pwg->settings ?? [])]);
        $this->order('8901260000000001236', ['paid' => '0']);
        $ol = OrderLine::sole();
        $this->assertSame(['waiting', null], [$ol->status, $ol->next_check_at]);
        $this->assertStringContainsString('waiting for payment', $ol->message);
    }
}

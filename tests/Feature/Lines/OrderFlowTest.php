<?php

namespace Tests\Feature\Lines;

use App\Inventory\SimStatus;
use App\Models\Carrier;
use App\Models\CarrierFunction;
use App\Models\Customer;
use App\Models\Line;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\PortIn;
use App\Models\Plan;
use App\Models\Sim;
use App\Models\SimBatch;
use App\Suppliers\Fake\FakeSupplier;
use Tests\Feature\Staff\StaffTestCase;

/** Activation orders as in the dealer portal (docs/portal-activation-spec.md): New activation and Add a line. */
class OrderFlowTest extends StaffTestCase
{
    private array $customer = ['first_name' => 'Maria', 'last_name' => 'Lopez', 'phone' => '(305) 555-0142', 'email' => 'maria@example.test',
        'address1' => '1 Main St', 'city' => 'Miami', 'state' => 'FL', 'zip' => '33101'];

    protected function setUp(): void
    {
        parent::setUp();
        FakeSupplier::$portStatus = [];
        $this->artisan('carriers:setup', ['--apply' => true]);
        $this->artisan('billing-codes:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-billing-codes.json'), '--apply' => true]);
        $this->artisan('carrier-plans:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-plans.json'), '--apply' => true]);
        $this->artisan('plans:load', ['file' => base_path('database/data/ecomobile-plans.json'), '--apply' => true]);
        CarrierFunction::where('carrier_id', Carrier::where('code', 'pwg')->value('id'))->whereIn('function', ['activate', 'port_in', 'sim_status', 'restore', 'change_plan', 'billing_code'])->update(['enabled' => true]);
        $this->staff('admin');
    }

    private function plan(): int
    {
        return Plan::where('code', 'ECO-1GB')->value('id');
    }

    private function line(string $iccid, array $extra = []): array
    {
        return array_replace_recursive(['carrier' => 'pwg', 'plan' => $this->plan(), 'esim' => '0', 'iccid' => $iccid, 'type' => 'new', 'wifi_calling' => '1'], $extra);
    }

    public function test_pages_open(): void
    {
        $this->get('/activation')->assertOk()->assertSee('New activation')->assertSee('Add another line')->assertSee('data-line-template', false);
        $this->get('/activation/add-line')->assertOk()->assertSee("Customer's phone number or account number", false);
        $this->get('/activation/add-line?q=3055559999')->assertSee('No active account found');
    }

    public function test_a_two_line_order_new_number_and_port(): void
    {
        $this->post('/activation', $this->customer + ['paid' => '1', 'lines' => [
            $this->line('8901260000000001236'),
            $this->line('8901260000000001244', ['type' => 'port', 'port' => ['number' => '3055550123', 'account' => '998877', 'pin' => '4321', 'same' => '1']]),
        ]])->assertRedirect();

        $order = Order::sole();
        $this->assertSame(['done', 2, 'new'], [$order->status, $order->line_count, $order->kind]);
        [$a, $b] = $order->lines->all();
        $this->assertSame(['active', 'port_pending'], [$a->status, $b->status]);
        $this->assertSame('active', Line::find($a->line_id)->status);
        $this->assertSame('porting', Line::find($b->line_id)->status);
        $this->assertSame(['Maria', 'Lopez', '1 Main St'], [PortIn::sole()->first_name, PortIn::sole()->last_name, PortIn::sole()->billing['street1']]);
        $c = Customer::sole();
        $this->assertSame('active', $c->status);
        $this->assertNotNull($c->account_number);
        $this->assertSame($c->id, $order->customer_id);

        $this->get("/orders/{$order->id}")->assertOk()->assertSee('Completed')->assertSee('Porting')->assertSee('Port (305) 555-0123')->assertDontSee('4321');
    }

    public function test_one_bad_line_stops_the_whole_order_and_nothing_is_kept(): void
    {
        $this->from('/activation')->post('/activation', $this->customer + ['lines' => [
            $this->line('8901260000000001236'),
            $this->line('8901260000000000000'),   // the fake carrier refuses this SIM
        ]])->assertRedirect('/activation')->assertSessionHasErrors(['order', 'lines.1.iccid']);
        $this->assertSame([0, 0, 0, 0], [Order::count(), OrderLine::count(), Line::count(), Customer::count()]);

        // The good SIM is free again: the same order with a good second line goes through.
        $this->post('/activation', $this->customer + ['lines' => [$this->line('8901260000000001236'), $this->line('8901260000000001251')]]);
        $this->assertSame('done', Order::sole()->status);
    }

    public function test_a_sim_is_never_in_two_orders(): void
    {
        $this->post('/activation', $this->customer + ['lines' => [$this->line('8901260000000001236'), $this->line('8901260000000001236')]])
            ->assertSessionHasErrors('lines.1.iccid');
        $this->post('/activation', $this->customer + ['lines' => [$this->line('8901260000000001236')]]);
        $this->post('/activation', $this->customer + ['lines' => [$this->line('8901260000000001236')]])->assertSessionHasErrors('lines');
        $this->assertSame(1, Order::count());
    }

    public function test_wifi_calling_off_sends_no_e911_address(): void
    {
        $this->post('/activation', $this->customer + ['lines' => [$this->line('8901260000000001236', ['wifi_calling' => '0'])]]);
        $line = Line::sole();
        $this->assertSame('off', $line->wifi_calling);
        $this->assertNull($line->e911);
        $this->assertFalse(OrderLine::sole()->wifi_calling);
    }

    public function test_esim_takes_the_next_free_esim_and_needs_the_imei(): void
    {
        $this->post('/activation', $this->customer + ['lines' => [$this->line('', ['esim' => '1'])]])->assertSessionHasErrors('lines.0.imei');
        $this->post('/activation', $this->customer + ['lines' => [$this->line('', ['esim' => '1', 'imei' => '356938035643809'])]])->assertSessionHasErrors('lines.0.esim');

        $batch = SimBatch::create(['supplier' => 'pwg', 'network' => 'tmo', 'type' => 'esim', 'reference' => 'e1', 'rows_in_file' => 1, 'rows_added' => 1, 'rows_skipped' => 0, 'imported_by' => 'test']);
        Sim::create(['iccid' => '8901260000000009999', 'supplier' => 'pwg', 'network' => 'tmo', 'type' => 'esim', 'sim_batch_id' => $batch->id, 'status' => SimStatus::InStock, 'activation_code' => 'LPA:1$x$y']);
        Sim::create(['iccid' => '8901260000000007777', 'supplier' => 'pwg', 'network' => 'tmo', 'type' => 'esim', 'sim_batch_id' => $batch->id, 'status' => SimStatus::InStock, 'activation_code' => 'LPA:1$x$z']);
        Sim::where('iccid', '8901260000000009999')->update(['status' => SimStatus::Void]);

        $this->post('/activation', $this->customer + ['lines' => [$this->line('', ['esim' => '1', 'imei' => '356938035643809'])]])->assertRedirect();
        $this->assertSame(['8901260000000007777', true, 'active'], [OrderLine::sole()->iccid, OrderLine::sole()->is_esim, OrderLine::sole()->status]);
        $this->assertSame(SimStatus::Used, Sim::where('iccid', '8901260000000007777')->value('status'));
    }

    public function test_add_a_line_to_an_active_account(): void
    {
        $this->post('/activation', $this->customer + ['lines' => [$this->line('8901260000000001236')]]);
        $c = Customer::sole();
        $number = Line::sole()->msisdn;

        $this->get('/activation/add-line?q='.$number)->assertOk()->assertSee($c->account_number)->assertSee('Activate');
        $this->get('/activation/add-line?q='.$c->account_number)->assertSee($c->account_number);
        $this->post("/activation/add-line/{$c->id}", ['lines' => [$this->line('8901260000000001244')]])->assertRedirect();

        $order = Order::latest('id')->first();
        $this->assertSame(['add', 'done', $c->id], [$order->kind, $order->status, $order->customer_id]);
        $this->assertSame(2, Line::where('customer_id', $c->id)->count());
        $this->assertSame(1, Customer::count());
    }

    public function test_live_check_and_csr_cannot_activate(): void
    {
        $this->postJson('/activation/check', ['what' => 'sim', 'carrier' => 'pwg', 'iccid' => '8901260000000000000'])->assertJson(['ok' => false]);
        $this->postJson('/activation/check', ['what' => 'sim', 'carrier' => 'pwg', 'iccid' => '8901260000000001236'])->assertJson(['ok' => true]);
        $this->postJson('/activation/check', ['what' => 'port', 'carrier' => 'pwg', 'number' => '3055550000'])->assertJson(['ok' => false]);
        $this->staff('csr');
        $this->get('/activation')->assertForbidden();
        $this->post('/activation', $this->customer + ['lines' => [$this->line('8901260000000001236')]])->assertForbidden();
    }
}

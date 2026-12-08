<?php

namespace Tests\Feature\Api;

use App\Channels\Signature;
use App\Models\Carrier;
use App\Models\CarrierFunction;
use App\Models\Channel;
use App\Models\Customer;
use App\Models\Line;
use App\Models\Order;
use App\Orders\OrderService;
use App\Suppliers\Fake\FakeSupplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Step 6: the BSS API for the dealer portal (docs/api-v1.md). Every request signed. */
class PortalApiTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-secret-not-real';

    private int $tick = 0;

    protected function setUp(): void
    {
        parent::setUp();
        FakeSupplier::reset();
        OrderService::$gateWait = 0;
        Channel::create(['code' => 'portal', 'name' => 'Dealer portal', 'key_id' => 'bss_test', 'secret' => self::SECRET, 'active' => true]);
        $this->artisan('carriers:setup', ['--apply' => true]);
        $this->artisan('billing-codes:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-billing-codes.json'), '--apply' => true]);
        $this->artisan('carrier-plans:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-plans.json'), '--apply' => true]);
        $this->artisan('plans:load', ['file' => base_path('database/data/ecomobile-plans.json'), '--apply' => true]);
        $pwg = Carrier::where('code', 'pwg')->sole();
        $pwg->update(['handled_by' => 'bss', 'settings' => ['suspend_plan' => '888'] + ($pwg->settings ?? [])]);
        CarrierFunction::where('carrier_id', $pwg->id)->whereIn('function', ['activate', 'port_in', 'sim_status', 'renew_plan', 'change_plan', 'billing_code', 'restore'])->update(['enabled' => true]);
    }

    protected function tearDown(): void
    {
        OrderService::$gateWait = 75;
        parent::tearDown();
    }

    private function api(string $method, string $path, array $body = []): TestResponse
    {
        $raw = $body ? json_encode($body) : '';
        $ts = (string) (time() + $this->tick++);   // each request its own signature

        $server = $this->transformHeadersToServerVars(['X-Key-Id' => 'bss_test', 'X-Timestamp' => $ts,
            'X-Signature' => Signature::make(self::SECRET, $ts, $method, $path, $raw), 'Accept' => 'application/json', 'Content-Type' => 'application/json']);

        return $this->call($method, $path, [], [], [], $server, $raw);
    }

    private function order(string $reference, array $over = []): array
    {
        return array_replace_recursive(['reference' => $reference, 'dealer' => 'D-1001', 'paid' => true,
            'customer' => ['first_name' => 'Maria', 'last_name' => 'Lopez', 'email' => 'maria@example.test', 'phone' => '3055550142',
                'address1' => '1 Main St', 'city' => 'Miami', 'state' => 'FL', 'zip' => '33101'],
            'lines' => [['network' => 'tmo', 'plan' => 'ECO-1GB', 'iccid' => '8901260000000001236', 'wifi_calling' => true]]], $over);
    }

    public function test_an_order_is_activated_and_a_retry_returns_the_same_answer(): void
    {
        // Checked now, answered at once (202 queued); the lines are activated right after the answer.
        $r = $this->api('POST', '/api/v1/orders', $this->order('P-1'))->assertStatus(202);
        $r->assertJsonPath('order.status', 'queued')->assertJsonPath('order.reference', 'P-1')->assertJsonPath('order.lines.0.status', 'pending');
        $order = Order::sole();
        $g = $this->api('GET', "/api/v1/orders/{$order->id}")->assertOk()->assertJsonPath('order.status', 'done')->assertJsonPath('order.lines.0.status', 'active')
            ->assertJsonPath('order.lines.0.network', 'tmo')->assertJsonPath('order.lines.0.plan', 'ECO-1GB');
        $this->assertStringNotContainsStringIgnoringCase('pwg', $g->getContent());
        $this->assertNotNull($g->json('order.customer.account'));
        $this->assertNull($order->fresh()->draft);   // the form (port PINs included) is erased once run
        $this->assertSame(['portal', 'P-1', 'D-1001'], [$order->channel, $order->reference, $order->dealer_ref]);

        // Retry after a timeout: same answer, nothing activated twice.
        $this->api('POST', '/api/v1/orders', $this->order('P-1'))->assertStatus(202)->assertHeader('X-Replayed', '1')->assertJsonPath('order.id', $order->id);
        $this->assertSame([1, 1], [Order::count(), Line::count()]);

        $this->api('GET', "/api/v1/orders/{$order->id}")->assertOk()->assertJsonPath('order.status', 'done');
        $this->api('GET', '/api/v1/orders?reference=P-1')->assertOk()->assertJsonPath('order.id', $order->id);
    }

    public function test_a_refused_order_keeps_nothing_and_can_be_sent_again_fixed(): void
    {
        $this->api('POST', '/api/v1/orders', $this->order('P-2', ['lines' => [['iccid' => '8901260000000000000']]]))
            ->assertStatus(422)->assertJsonPath('error.code', 'refused')->assertJsonStructure(['error' => ['message', 'fields' => ['lines.0.iccid']]]);
        $this->assertSame([0, 0, 0], [Order::count(), Line::count(), Customer::count()]);
        $this->api('POST', '/api/v1/orders', $this->order('P-2'))->assertStatus(202);

        $this->api('POST', '/api/v1/orders', $this->order('P-3', ['lines' => [['network' => 'xyz', 'plan' => 'NOPE']]]))
            ->assertStatus(422)->assertJsonPath('error.fields', ['lines.0.network' => 'Unknown network, or not taking activations now.', 'lines.0.plan' => 'Unknown plan code.']);
        $this->api('POST', '/api/v1/orders', ['lines' => []])->assertStatus(422)->assertJsonPath('error.fields.reference', 'Required.');
    }

    public function test_add_a_line_and_port_in_and_lookups(): void
    {
        $this->api('POST', '/api/v1/orders', $this->order('P-4'))->assertStatus(202);
        $account = Customer::sole()->account_number;
        $r = $this->api('POST', '/api/v1/orders', ['reference' => 'P-5', 'account' => $account, 'lines' => [['network' => 'tmo', 'plan' => 'ECO-1GB',
            'iccid' => '8901260000000001244', 'type' => 'port', 'port' => ['number' => '3055550123', 'account' => '998877', 'pin' => '4321']]]])->assertStatus(202);
        $r->assertJsonPath('order.kind', 'add')->assertJsonPath('order.lines.0.port_number', '3055550123');
        $this->assertStringNotContainsString('4321', $r->getContent());
        $this->api('GET', '/api/v1/orders/'.$r->json('order.id'))->assertJsonPath('order.lines.0.status', 'port_pending');
        $this->assertSame(1, Customer::count());

        $this->api('GET', '/api/v1/lines/3055550123')->assertOk()->assertJsonPath('line.status', 'porting')->assertJsonPath('line.port.status', 'pending')->assertJsonPath('line.account', $account);
        $this->api('GET', '/api/v1/lines/2125550000')->assertNotFound();
        $this->api('POST', '/api/v1/orders', ['reference' => 'P-6', 'account' => 'EM9999999', 'lines' => [['network' => 'tmo', 'plan' => 'ECO-1GB', 'iccid' => '8901260000000001251']]])
            ->assertStatus(422)->assertJsonPath('error.fields.account', 'Not found or not active.');
    }

    public function test_top_up_renews_once_per_reference(): void
    {
        $this->api('POST', '/api/v1/orders', $this->order('P-7'))->assertStatus(202);
        $line = Line::sole();
        $before = $line->paid_through;
        $this->api('POST', "/api/v1/lines/{$line->msisdn}/top-up", ['reference' => 'T-1', 'plan' => 'ECO-1GB'])->assertOk()->assertJsonPath('ok', true);
        $after = $line->fresh()->paid_through;
        $this->assertTrue($after->gt($before));
        $this->api('POST', "/api/v1/lines/{$line->msisdn}/top-up", ['reference' => 'T-1', 'plan' => 'ECO-1GB'])->assertOk()->assertHeader('X-Replayed', '1');
        $this->assertEquals($after, $line->fresh()->paid_through);   // not renewed twice
        $this->api('POST', "/api/v1/lines/{$line->msisdn}/top-up", ['reference' => 'T-2', 'plan' => 'NOPE'])->assertStatus(422);
    }

    public function test_checks_and_signature(): void
    {
        $this->api('POST', '/api/v1/checks/sim', ['network' => 'tmo', 'iccid' => '8901260000000001236'])->assertOk()->assertJsonPath('ok', true);
        $bad = $this->api('POST', '/api/v1/checks/sim', ['network' => 'tmo', 'iccid' => '8901260000000000000'])->assertOk()->assertJsonPath('ok', false);
        $this->assertStringNotContainsStringIgnoringCase('pwg', $bad->getContent());
        $this->api('POST', '/api/v1/checks/port', ['network' => 'tmo', 'number' => '3055550000'])->assertJsonPath('ok', false);
        $this->postJson('/api/v1/orders', $this->order('P-9'))->assertUnauthorized();
        $this->assertSame(0, Order::count());
    }

    public function test_device_check(): void
    {
        CarrierFunction::where('carrier_id', Carrier::where('code', 'pwg')->value('id'))->where('function', 'device_check')->update(['enabled' => true]);
        $this->api('POST', '/api/v1/checks/device', ['network' => 'tmo', 'imei' => '356938035643809'])->assertOk()->assertJsonPath('ok', true)
            ->assertJsonPath('device.esim', true)->assertJsonPath('device.model', 'IPHONE 13');
        $this->api('POST', '/api/v1/checks/device', ['network' => 'tmo', 'imei' => '356938035640000'])->assertJsonPath('ok', false)
            ->assertJsonPath('message', 'This phone does not work on the network (3G only).');
        $this->api('POST', '/api/v1/checks/device', ['network' => 'tmo', 'imei' => '12'])->assertStatus(422);
    }

    public function test_portal_plan_id_unfinished_list_and_queued_safety_net(): void
    {
        \App\Models\Plan::where('code', 'ECO-1GB')->update(['portal_plan_id' => '100103']);
        $this->api('POST', '/api/v1/orders', $this->order('P-20', ['lines' => [['plan' => '100103']]]))->assertStatus(202);
        $this->assertSame('ECO-1GB', \App\Models\OrderLine::sole()->plan->code);

        // A queued order whose run was missed: the order watch runs it.
        $order = Order::sole();
        $order->update(['status' => 'queued', 'draft' => ['form' => ['lines' => [['carrier' => 'pwg', 'plan' => \App\Models\Plan::where('code', 'ECO-1GB')->value('id'), 'iccid' => '8901260000000001244', 'type' => 'new']], 'paid' => '1'],
            'customer' => ['first_name' => 'Ana', 'last_name' => 'Diaz', 'state' => 'FL', 'zip' => '33101', 'address1' => '1 Main St', 'city' => 'Miami'], 'zip' => '33101', 'add_to' => null, 'by' => 'test']]);
        $order->lines()->update(['iccid' => '8901260000000001244', 'lock_key' => '8901260000000001244', 'status' => 'pending']);
        $this->api('GET', '/api/v1/orders?status=unfinished')->assertOk()->assertJsonCount(1, 'orders')->assertJsonPath('orders.0.status', 'queued');
        $this->travel(2)->minutes();
        $this->artisan('orders:watch');
        $this->assertSame('done', $order->fresh()->status);
        $this->api('GET', '/api/v1/orders?status=unfinished')->assertJsonCount(0, 'orders');
    }

    public function test_esim_data_and_port_fix_and_cancel(): void
    {
        $batch = \App\Models\SimBatch::create(['supplier' => 'pwg', 'network' => 'tmo', 'type' => 'esim', 'reference' => 'e1', 'rows_in_file' => 1, 'rows_added' => 1, 'rows_skipped' => 0, 'imported_by' => 'test']);
        \App\Models\Sim::create(['iccid' => '8901260000000007777', 'supplier' => 'pwg', 'network' => 'tmo', 'type' => 'esim', 'sim_batch_id' => $batch->id,
            'status' => \App\Inventory\SimStatus::InStock, 'activation_code' => 'LPA:1$smdp.example.test$K2-ABCD']);
        $this->api('POST', '/api/v1/orders', $this->order('P-30', ['lines' => [['iccid' => null, 'esim' => true, 'imei' => '356938035643809']]]))->assertStatus(202);
        $number = Line::where('iccid', '8901260000000007777')->value('msisdn');
        $this->api('GET', "/api/v1/lines/{$number}/esim?reason=dealer%20showing%20QR")->assertOk()->assertJsonPath('esim.matching_id', 'K2-ABCD')
            ->assertJsonPath('esim.smdp_address', 'smdp.example.test');
        $this->assertSame('dealer showing QR', \App\Models\SensitiveAccess::sole()->reason);

        $this->api('POST', '/api/v1/orders', ['reference' => 'P-31', 'account' => Customer::sole()->account_number, 'lines' => [['network' => 'tmo', 'plan' => 'ECO-1GB',
            'iccid' => '8901260000000001244', 'type' => 'port', 'port' => ['number' => '3055550123', 'account' => '998877', 'pin' => '4321']]]])->assertStatus(202);
        $this->api('POST', '/api/v1/lines/3055550123/port/fix', ['pin' => '9999', 'first_name' => 'Maria', 'last_name' => 'Lopez', 'address1' => '2 Bay Rd',
            'city' => 'Miami', 'state' => 'FL', 'zip' => '33139'])->assertOk()->assertJsonPath('ok', true);
        $this->assertSame(['9999', '2 Bay Rd'], [\App\Models\PortIn::sole()->old_pin, \App\Models\PortIn::sole()->billing['street1']]);
        $this->api('POST', '/api/v1/lines/3055550123/port/cancel', ['reason' => 'customer changed mind'])->assertOk()->assertJsonPath('line.port.status', 'cancelled');
        $this->api('POST', '/api/v1/lines/3055550123/port/cancel', [])->assertNotFound();
    }
}

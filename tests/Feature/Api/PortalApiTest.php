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
        $r = $this->api('POST', '/api/v1/orders', $this->order('P-1'))->assertCreated();
        $r->assertJsonPath('order.status', 'done')->assertJsonPath('order.reference', 'P-1')->assertJsonPath('order.lines.0.status', 'active')
            ->assertJsonPath('order.lines.0.network', 'tmo')->assertJsonPath('order.lines.0.plan', 'ECO-1GB');
        $this->assertStringNotContainsStringIgnoringCase('pwg', $r->getContent());
        $this->assertNotNull($r->json('order.customer.account'));
        $order = Order::sole();
        $this->assertSame(['portal', 'P-1', 'D-1001'], [$order->channel, $order->reference, $order->dealer_ref]);

        // Retry after a timeout: same answer, nothing activated twice.
        $this->api('POST', '/api/v1/orders', $this->order('P-1'))->assertCreated()->assertHeader('X-Replayed', '1')->assertJsonPath('order.id', $order->id);
        $this->assertSame([1, 1], [Order::count(), Line::count()]);

        $this->api('GET', "/api/v1/orders/{$order->id}")->assertOk()->assertJsonPath('order.status', 'done');
        $this->api('GET', '/api/v1/orders?reference=P-1')->assertOk()->assertJsonPath('order.id', $order->id);
    }

    public function test_a_refused_order_keeps_nothing_and_can_be_sent_again_fixed(): void
    {
        $this->api('POST', '/api/v1/orders', $this->order('P-2', ['lines' => [['iccid' => '8901260000000000000']]]))
            ->assertStatus(422)->assertJsonPath('error.code', 'refused')->assertJsonStructure(['error' => ['message', 'fields' => ['lines.0.iccid']]]);
        $this->assertSame([0, 0, 0], [Order::count(), Line::count(), Customer::count()]);
        $this->api('POST', '/api/v1/orders', $this->order('P-2'))->assertCreated();

        $this->api('POST', '/api/v1/orders', $this->order('P-3', ['lines' => [['network' => 'xyz', 'plan' => 'NOPE']]]))
            ->assertStatus(422)->assertJsonPath('error.fields', ['lines.0.network' => 'Unknown network, or not taking activations now.', 'lines.0.plan' => 'Unknown plan code.']);
        $this->api('POST', '/api/v1/orders', ['lines' => []])->assertStatus(422)->assertJsonPath('error.fields.reference', 'Required.');
    }

    public function test_add_a_line_and_port_in_and_lookups(): void
    {
        $this->api('POST', '/api/v1/orders', $this->order('P-4'))->assertCreated();
        $account = Customer::sole()->account_number;
        $r = $this->api('POST', '/api/v1/orders', ['reference' => 'P-5', 'account' => $account, 'lines' => [['network' => 'tmo', 'plan' => 'ECO-1GB',
            'iccid' => '8901260000000001244', 'type' => 'port', 'port' => ['number' => '3055550123', 'account' => '998877', 'pin' => '4321']]]])->assertCreated();
        $r->assertJsonPath('order.kind', 'add')->assertJsonPath('order.lines.0.status', 'port_pending')->assertJsonPath('order.lines.0.port_number', '3055550123');
        $this->assertStringNotContainsString('4321', $r->getContent());
        $this->assertSame(1, Customer::count());

        $this->api('GET', '/api/v1/lines/3055550123')->assertOk()->assertJsonPath('line.status', 'porting')->assertJsonPath('line.port.status', 'pending')->assertJsonPath('line.account', $account);
        $this->api('GET', '/api/v1/lines/2125550000')->assertNotFound();
        $this->api('POST', '/api/v1/orders', ['reference' => 'P-6', 'account' => 'EM9999999', 'lines' => [['network' => 'tmo', 'plan' => 'ECO-1GB', 'iccid' => '8901260000000001251']]])
            ->assertStatus(422)->assertJsonPath('error.fields.account', 'Not found or not active.');
    }

    public function test_top_up_renews_once_per_reference(): void
    {
        $this->api('POST', '/api/v1/orders', $this->order('P-7'))->assertCreated();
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
}

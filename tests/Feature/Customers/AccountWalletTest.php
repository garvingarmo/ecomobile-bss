<?php

namespace Tests\Feature\Customers;

use App\Billing\RenewalPrice;
use App\Billing\Wallet;
use App\Channels\Signature;
use App\Models\Carrier;
use App\Models\CarrierFunction;
use App\Models\Channel;
use App\Models\Customer;
use App\Models\Line;
use App\Models\Order;
use App\Models\Plan;
use App\Models\PlanLineDiscount;
use App\Models\SensitiveAccess;
use App\Models\WalletEntry;
use App\Orders\OrderService;
use App\Suppliers\Fake\FakeSupplier;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Staff\StaffTestCase;

/** Accounts step 1 (docs/accounts-design.md): the account wallet, renewals from it, multi-line discount, account details. */
class AccountWalletTest extends StaffTestCase
{
    private array $customer = ['first_name' => 'Maria', 'last_name' => 'Lopez', 'phone' => '3055550142', 'email' => 'maria@example.test',
        'address1' => '1 Main St', 'city' => 'Miami', 'state' => 'FL', 'zip' => '33101'];

    private Carrier $pwg;

    private int $tick = 0;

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
        $this->pwg->update(['handled_by' => 'bss', 'settings' => ['suspend_plan' => '888'] + ($this->pwg->settings ?? [])]);
        CarrierFunction::where('carrier_id', $this->pwg->id)->whereIn('function', ['activate', 'sim_status', 'renew_plan', 'change_plan', 'billing_code', 'suspend', 'restore'])->update(['enabled' => true]);
        $this->staff('admin');
    }

    protected function tearDown(): void
    {
        OrderService::$gateWait = 75;
        parent::tearDown();
    }

    private function plan(): Plan
    {
        return Plan::where('code', 'ECO-1GB')->sole();
    }

    private function order(array $iccids, bool $paid = true): void
    {
        $this->post('/activation', $this->customer + ['paid' => $paid ? '1' : '0', 'lines' => array_map(fn ($i) => ['carrier' => 'pwg', 'plan' => $this->plan()->id,
            'esim' => '0', 'iccid' => $i, 'type' => 'new', 'wifi_calling' => '1'], $iccids)]);
    }

    public function test_an_order_pays_into_the_wallet_and_each_line_takes_its_first_period(): void
    {
        $this->order(['8901260000000001236']);
        $c = Customer::sole();
        $this->assertSame(0, $c->wallet_cents);
        $this->assertSame([['credit', 'payment', 1000], ['debit', 'activation', 1000]],
            WalletEntry::orderBy('id')->get()->map(fn ($e) => [$e->kind, $e->type, $e->amount_cents])->all());
        $this->post(route('staff.profile.verify', $c), ['method' => 'skipped', 'reason' => 'test look']);
        $this->get("/customers/{$c->id}?tab=billing")->assertSee('Wallet')->assertSee('Activation')->assertSee('order:'.Order::sole()->id.':1');
    }

    public function test_a_line_that_does_not_activate_takes_nothing(): void
    {
        $this->order(['8901260000000001236', '8901260000000001244']);
        $c = Customer::sole();
        FakeSupplier::$noAnswer = [];
        $this->post("/activation/add-line/{$c->id}", ['lines' => [['carrier' => 'pwg', 'plan' => $this->plan()->id, 'esim' => '0', 'iccid' => '8901260000000001251', 'type' => 'new']]]);
        $this->assertSame(0, $c->fresh()->wallet_cents);   // every paid line took exactly its payment
    }

    public function test_multi_line_discount_lowers_the_extra_lines(): void
    {
        PlanLineDiscount::create(['plan_id' => $this->plan()->id, 'line_count' => 2, 'discount_cents' => 200]);
        $this->order(['8901260000000001236', '8901260000000001244']);
        $lines = Line::orderBy('id')->get();
        $q = app(RenewalPrice::class);
        $this->assertSame([800, 800], [$q->forLine($lines[0])['total'], $q->forLine($lines[1])['total']]);   // $10 − $2 each with 2 lines
        $this->assertSame([2, 1000, 800], [$q->forLine($lines[1])['lines'], 1000, 800]);
    }

    public function test_at_expiry_the_wallet_renews_the_line_or_it_is_suspended(): void
    {
        $this->order(['8901260000000001236', '8901260000000001244']);
        [$a, $b] = Line::orderBy('id')->get()->all();
        $c = Customer::sole();
        app(Wallet::class)->credit($c, 1000, 'payment', 'test');   // enough for one renewal
        Line::query()->update(['paid_through' => now()->subMinute()]);

        $this->artisan('lines:suspend-expired')->assertSuccessful();
        $a->refresh();
        $b->refresh();
        $this->assertTrue($a->paid_through->isFuture());              // the first line renewed from the wallet
        $this->assertSame(['active', 'suspended'], [$a->status, $b->status]);   // the second: not enough left
        $this->assertSame(0, $c->fresh()->wallet_cents);
        $this->assertSame('renewal', WalletEntry::where('kind', 'debit')->latest('id')->value('type'));

        // A payment brings the suspended line back, paid from the wallet.
        $this->post("/lines/{$b->id}/top-up", ['plan' => $this->plan()->id, 'method' => 'cash'])->assertSessionHas('ok');
        $this->assertSame('active', $b->fresh()->status);
        $this->assertSame(0, $c->fresh()->wallet_cents);
        $this->assertSame(['payment', 'cash'], [WalletEntry::where('kind', 'credit')->latest('id')->value('type'), WalletEntry::where('kind', 'credit')->latest('id')->value('method')]);
    }

    public function test_staff_payment_adjustment_and_refused_debit(): void
    {
        $this->order(['8901260000000001236']);
        $c = Customer::sole();
        $this->post("/customers/{$c->id}/wallet/payment", ['amount' => '25.50', 'method' => 'cash', 'note' => 'paid at store'])->assertSessionHas('ok');
        $this->assertSame(2550, $c->fresh()->wallet_cents);
        $this->post("/customers/{$c->id}/wallet/adjust", ['direction' => 'debit', 'amount' => '30', 'reason' => 'correction test'])->assertSessionHasErrors('amount');
        $this->post("/customers/{$c->id}/wallet/adjust", ['direction' => 'debit', 'amount' => '5.50', 'reason' => 'correction test'])->assertSessionHas('ok');
        $this->assertSame(2000, $c->fresh()->wallet_cents);
        $this->assertSame(2000, WalletEntry::latest('id')->value('balance_cents'));

        $this->staff('csr');
        $this->post("/customers/{$c->id}/wallet/payment", ['amount' => '5', 'method' => 'cash'])->assertForbidden();
        $this->post(route('staff.profile.verify', $c), ['method' => 'skipped', 'reason' => 'test look']);
        $this->get("/customers/{$c->id}")->assertOk()->assertSee('$20.00');
    }

    public function test_account_details_contacts_addresses_and_port_out_pin(): void
    {
        $this->order(['8901260000000001236']);
        $c = Customer::sole();
        $this->post("/customers/{$c->id}/details", ['type' => 'business', 'business_name' => 'Lopez Bakery', 'language' => 'es', 'dealer_ref' => 'D-7',
            'store_ref' => 'S-2', 'port_out_pin' => '482916'])->assertSessionHas('ok');
        $c->refresh();
        $this->assertSame(['business', 'Lopez Bakery', 'es', '482916'], [$c->type, $c->business_name, $c->language, $c->port_out_pin]);
        $this->post("/customers/{$c->id}/contacts", ['first_name' => 'Ana', 'last_name' => 'Lopez', 'phone' => '(305) 555-0100', 'sms_opt_in' => '1'])->assertSessionHas('ok');
        $this->post("/customers/{$c->id}/addresses/billing", ['address1' => '9 Bay Rd', 'city' => 'Miami', 'state' => 'FL', 'zip' => '33139'])->assertSessionHas('ok');
        $this->post(route('staff.profile.verify', $c), ['method' => 'skipped', 'reason' => 'test look']);
        $this->get("/customers/{$c->id}")->assertSee('Lopez Bakery')->assertSee('Ana Lopez')->assertSee('9 Bay Rd, Miami, FL 33139')->assertDontSee('482916');

        $this->post("/customers/{$c->id}/port-out-pin", ['reason' => 'customer leaving'])->assertSessionHas('port_out_pin', '482916');
        $this->assertSame('port_out_pin', SensitiveAccess::sole()->what);
    }

    private function api(string $method, string $path, array $body = []): TestResponse
    {
        $raw = $body ? json_encode($body) : '';
        $ts = (string) (time() + $this->tick++);
        $server = $this->transformHeadersToServerVars(['X-Key-Id' => 'bss_acc', 'X-Timestamp' => $ts,
            'X-Signature' => Signature::make('acc-secret', $ts, $method, $path, $raw), 'Accept' => 'application/json', 'Content-Type' => 'application/json']);

        return $this->call($method, $path, [], [], [], $server, $raw);
    }

    public function test_api_top_up_by_amount_and_account_lookup(): void
    {
        Channel::create(['code' => 'portal', 'name' => 'Dealer portal', 'key_id' => 'bss_acc', 'secret' => 'acc-secret', 'active' => true]);
        $this->order(['8901260000000001236']);
        $line = Line::sole();
        $c = Customer::sole();
        $until = $line->paid_through;

        // Active line, money only: into the wallet; it renews by itself at its date.
        $this->api('POST', "/api/v1/lines/{$line->msisdn}/top-up", ['reference' => 'TU-1', 'amount_cents' => 1500])->assertOk()
            ->assertJsonPath('applied', false)->assertJsonPath('wallet_cents', 1500);
        $this->assertEquals($until, $line->fresh()->paid_through);
        $this->api('POST', "/api/v1/lines/{$line->msisdn}/top-up", ['reference' => 'TU-1', 'amount_cents' => 1500])->assertHeader('X-Replayed', '1');
        $this->assertSame(1500, $c->fresh()->wallet_cents);

        // A suspended line comes back as soon as the wallet holds its price ($15.00 + $1.00 ≥ $10.00).
        app(\App\Lines\LineService::class)->suspend($line->fresh(), 'test');
        $this->api('POST', "/api/v1/lines/{$line->msisdn}/top-up", ['reference' => 'TU-2', 'amount_cents' => 100])->assertOk()
            ->assertJsonPath('applied', true)->assertJsonPath('line.status', 'active')->assertJsonPath('wallet_cents', 600);

        // Not enough yet: the money waits in the wallet and the line stays suspended.
        app(\App\Billing\Wallet::class)->debit($c->fresh(), 600, 'adjustment', 'test');
        app(\App\Lines\LineService::class)->suspend($line->fresh(), 'test');
        $this->api('POST', "/api/v1/lines/{$line->msisdn}/top-up", ['reference' => 'TU-3', 'amount_cents' => 400])->assertOk()
            ->assertJsonPath('applied', false)->assertJsonPath('line.status', 'suspended')->assertJsonPath('wallet_cents', 400);
        $this->assertStringContainsString('not enough yet', \Illuminate\Support\Facades\DB::table('api_requests')->where('reference', 'TU-3')->value('response'));
    }

    public function test_api_account_lookup(): void
    {
        Channel::create(['code' => 'portal', 'name' => 'Dealer portal', 'key_id' => 'bss_acc', 'secret' => 'acc-secret', 'active' => true]);
        $this->order(['8901260000000001236', '8901260000000001244']);
        $c = Customer::sole();
        $this->api('GET', '/api/v1/accounts/'.$c->account_number)->assertOk()->assertJsonPath('account.wallet_cents', 0)
            ->assertJsonCount(2, 'account.lines')->assertJsonPath('account.lines.0.renewal_cents', 1000);
        $this->api('GET', '/api/v1/accounts/EM9999999')->assertNotFound();
    }
}

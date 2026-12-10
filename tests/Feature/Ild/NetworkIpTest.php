<?php

namespace Tests\Feature\Ild;

use App\Ild\IldService;
use App\Models\Carrier;
use App\Models\Customer;
use App\Models\IldAccount;
use App\Models\Line;
use App\Models\Plan;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Staff\StaffTestCase;

/** NetworkIP PINs (owner, Dec 9 2026): every BSS-run PWG line has one, linked to its number; international calling top-ups. */
class NetworkIpTest extends StaffTestCase
{
    /** NetworkIP's accounts: pin => registered numbers */
    private array $pins = [];

    /** NetworkIP refuses every method with 7001 (a missing permission). */
    private bool $deny = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('carriers:setup', ['--apply' => true]);
        $this->artisan('billing-codes:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-billing-codes.json'), '--apply' => true]);
        $this->artisan('carrier-plans:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-plans.json'), '--apply' => true]);
        $this->artisan('plans:load', ['file' => base_path('database/data/ecomobile-plans.json'), '--apply' => true]);
        Carrier::where('code', 'pwg')->update(['handled_by' => 'bss']);
        config(['services.networkip' => array_merge(config('services.networkip'), ['enabled' => true, 'base_url' => 'https://nip.test/mobileopild',
            'username' => 'eco', 'check_key' => 'not-a-real-key', 'customer' => 'CUST', 'sub_customer' => 'ECOMOBILEAPI'])]);
        Http::fake(function (HttpRequest $r) {
            if (! str_contains($r->url(), 'nip.test')) {
                return null;   // another service's stand-in answers
            }
            if ($this->deny) {
                return Http::response('faultCode=7001&faultString=Permission denied');
            }
            $f = $r->data();
            $ok = fn (array $x = []) => Http::response(http_build_query(['faultCode' => 0, 'faultString' => 'OK'] + $x));

            return match ($f['method']) {
                'findPinByRegisteredPhoneNumber' => ($pin = collect($this->pins)->search(fn ($n) => in_array($f['phoneNumber'], $n, true))) !== false
                    ? $ok(['pin' => $pin]) : Http::response('faultCode=404&faultString=PIN not found'),
                'createAccount' => tap($ok(), function () use ($f) { $this->pins[$f['account']] = []; }),
                'addRegisteredPhoneNumber' => tap($ok(), function () use ($f) { $this->pins[$f['pin']][] = $f['phoneNumber']; }),
                'requestAccountReload' => $ok(['unlimitedEnabled' => 'true']),
                'removeRegisteredPhoneNumber' => tap($ok(), function () use ($f) { $this->pins[$f['pin']] = array_values(array_diff($this->pins[$f['pin']] ?? [], [$f['phoneNumber']])); }),
                'findAccountByRegisteredPhoneNumber' => ($acct = collect($this->pins)->search(fn ($n) => in_array($f['phoneNumber'], $n, true))) !== false
                    ? $ok(['account' => $acct, 'customer' => 'CUST', 'accountStatus' => 'A', 'ildBalance' => '1.5', 'unlimitedEnabled' => 'true', 'unlimitedExpire' => '2026-12-31'])
                    : Http::response('faultCode=7015&faultString=NO_DATA_FOUND'),
                'getAccountDetails' => isset($this->pins[$f['account']]) ? $ok(['account' => $f['account'], 'customer' => 'CUST', 'accountStatus' => 'A', 'ildBalance' => '2.5'])
                    : Http::response('faultCode=7012&faultString=NO_ACCESS'),
                default => Http::response('faultCode=1&faultString=unknown'),
            };
        });
    }

    private function line(string $msisdn = '3055550170'): Line
    {
        $c = Customer::create(['first_name' => 'Ana', 'last_name' => 'Ruiz', 'pin' => '4821', 'created_by' => 'test']);

        return Line::create(['customer_id' => $c->id, 'carrier_id' => Carrier::where('code', 'pwg')->value('id'), 'plan_id' => Plan::first()->id,
            'msisdn' => $msisdn, 'iccid' => '8901260000000001700', 'zip' => '33101', 'status' => 'active', 'created_by' => 'test']);
    }

    public function test_a_line_gets_its_pin_linked_to_its_number_and_relinked_when_the_number_changes(): void
    {
        $line = $this->line();   // the line's start creates the PIN at once
        $a = IldAccount::where('line_id', $line->id)->sole();
        $this->assertSame(['20000001', '20000001', '3055550170', 'active'], [$a->pin, $a->netip_account_id, $a->registered_msisdn, $a->status]);   // EcoMobile's own IDs from 20000001
        $this->assertSame(['3055550170'], $this->pins['20000001']);
        $first = Http::recorded()->map(fn ($x) => $x[0]->data())->firstWhere('method', 'createAccount');
        $this->assertSame([md5('not-a-real-key20000001'), 'CUST', 'ECOMOBILEAPI', 'PAYGo', 'Unlimited'],
            [$first['check'], $first['customer'], $first['dnisSet'], $first['retailPlan'], $first['unlimitedRatePlan']]);

        $line->update(['msisdn' => '3055550171']);   // number change
        $this->assertSame(['3055550171', '20000001'], [$a->fresh()->registered_msisdn, $a->fresh()->pin]);   // same account, new number
        $this->assertSame(['3055550171'], $this->pins['20000001']);   // the old number came off
        $this->assertSame(1, \App\Models\SupplierCall::where('supplier', 'networkip')->where('operation', 'createAccount')->count());
        $this->assertArrayNotHasKey('check', \App\Models\SupplierCall::where('supplier', 'networkip')->first()->request);   // never logged
    }

    public function test_lines_run_by_telgoo5_or_with_networkip_off_get_nothing_and_the_command_catches_up(): void
    {
        config(['services.networkip.enabled' => false]);
        $line = $this->line();
        $this->assertSame(0, IldAccount::count());
        config(['services.networkip.enabled' => true]);
        $this->artisan('ild:ensure')->assertSuccessful();
        $this->assertSame('active', IldAccount::where('line_id', $line->id)->value('status'));

        config(['services.networkip.enabled' => false]);
        $t5 = $this->line('3055550180');
        $t5->update(['managed_by' => 'telgoo5']);
        config(['services.networkip.enabled' => true]);
        $this->assertSame('not needed', app(IldService::class)->ensure($t5));
    }

    public function test_unlimited_free_by_staff_paygo_paid_and_a_kind_without_code_is_not_sent(): void
    {
        $line = $this->line();
        $base = Plan::first();
        $svc = app(\App\Plans\PlanService::class);
        $mk = function (string $code, string $kind) use ($svc, $base) {
            $p = $svc->create(array_merge($base->only(\App\Plans\PlanService::DETAIL_FIELDS), ['code' => $code, 'kind' => 'addon', 'addon_type' => 'ild', 'ild_kind' => $kind,
                'portal_plan_id' => null, 't5_plan_code' => 'X', 'name' => $code]), 'test', 'test');
            $svc->setPrice($p, ['price' => 1000, 'activation_fee' => 0, 'sim_fee' => 0], null, 'next_renewal', 'test', 'test');
            $svc->setStatus($p->fresh(), 'active', 'test', 'test');

            return $p;
        };
        $mk('ILD-UNL', 'unlimited');
        $mk('ILD-PAYGO', 'paygo');
        $this->staff('admin');
        $this->get(route('staff.lines.show', $line))->assertOk()->assertSee('International calling')->assertSee('Set (…0001)');   // account 20000001
        $this->post(route('staff.lines.ild.top-up', $line), ['addon' => 'ILD-UNL', 'free' => '1', 'reason' => 'courtesy'])->assertSessionHas('ok', 'ILD-UNL given free.');
        $reload = Http::recorded()->map(fn ($x) => $x[0]->data())->firstWhere('method', 'requestAccountReload');
        $this->assertSame(['UILD', 'Unlimited', '10.00', '20000001'], [$reload['transCode'], $reload['retailPlan'], $reload['adjustment'], $reload['account']]);   // account 20000001
        $this->post(route('staff.lines.ild.top-up', $line), ['addon' => 'ILD-PAYGO', 'free' => '0', 'reason' => 'bought'])->assertSessionHas('ok');
        $this->assertSame(['RILD', 'PAYGo'], array_values(collect(Http::recorded()->map(fn ($x) => $x[0]->data())->where('method', 'requestAccountReload')->last())->only(['transCode', 'retailPlan'])->all()));
        config(['services.networkip.trans_code_promo' => '']);   // a kind with no code is not sent
        $this->assertFalse(app(IldService::class)->topUp($line, tap(Plan::where('code', 'ILD-PAYGO')->sole())->forceFill(['ild_kind' => 'promo']), false, 'test')['ok']);
    }

    public function test_the_telgoo5_lookup_shows_the_netip_account_from_networkip_even_with_pin_creation_off(): void
    {
        config(['services.networkip.enabled' => false]);
        $this->pins['10000897'] = ['6196777775'];
        config(['services.telgoo5' => array_merge(config('services.telgoo5'), ['enabled' => true, 'base_url' => 'https://t5.test:8080', 'vendor_id' => 'V',
            'username' => 'u', 'password' => 'not-a-real-password', 'pin' => '0', 'agent_id' => 'a'])]);
        Http::fake(['t5.test*' => fn ($r) => str_ends_with($r->url(), '/authenticate') ? Http::response(['msg_code' => 'RESTAPI000', 'token' => 'T'])
            : Http::response(['msg_code' => 'RESTAPI000', 'token' => 'T2', 'data' => [['enrollment_id' => 'A7', 'mdn' => '6196777775', 'status' => 'Active', 'carrier' => 'TMB']]])]);
        $this->staff('admin');
        $this->get(route('staff.telgoo5.lookup', ['q' => '6196777775']))->assertOk()->assertSee('NetIP account ID')->assertSee('10000897');
    }

    /** Settings > Integrations: NetworkIP's Test (read-only lookup), from the list; API clients and BlueConnects have one too. */
    public function test_every_integration_has_a_test_and_networkip_reads_a_line(): void
    {
        foreach (array_keys(\App\Integrations\Integrations::all()) as $key) {
            $this->assertTrue(\App\Integrations\IntegrationTester::testable($key), $key);
        }
        $this->line('3055550171');   // its PIN is created and linked as the line starts
        $this->staff('admin');
        $this->get(route('staff.integrations'))->assertOk()->assertSee('>Test</button>', false);
        $this->post(route('staff.integrations.test', 'networkip'), ['back' => 'list'])->assertRedirect(route('staff.integrations'))->assertSessionHas('ok');
        $this->assertSame('Connected', \App\Integrations\IntegrationTester::last('networkip')['title']);
        $this->post(route('staff.integrations.test', 'api_clients'))->assertRedirect();
        $this->assertSame('No clients', \App\Integrations\IntegrationTester::last('api_clients')['title']);
        $this->post(route('staff.integrations.test', 'bc'))->assertRedirect();
        $this->assertSame('No line to look up', \App\Integrations\IntegrationTester::last('bc')['title']);
    }

    /** A Telgoo5 line's international calling is read from NetworkIP on the profile (Telgoo5 manages the account). */
    public function test_the_profile_shows_the_netip_account_of_a_telgoo5_line(): void
    {
        config(['services.networkip.enabled' => false]);
        $this->pins['10000897'] = ['6196777775'];
        $line = $this->line('6196777775');
        $line->forceFill(['managed_by' => 'telgoo5'])->saveQuietly();
        $this->staff('csr');
        $this->post(route('staff.profile.verify', $line->customer), ['method' => 'skipped', 'reason' => 'test look']);
        $this->get(route('staff.customers.show', [$line->customer, 'tab' => 'lines']))->assertOk()->assertSee('Account 10000897 · active · unlimited until 2026-12-31 · ILD $1.50')->assertDontSee('Not set up');
        $this->assertSame('10000897', $line->fresh()->t5_data['netip_account']);
        $this->get(route('staff.customers.show', $line->customer))->assertSee('10000897');   // overview
        $this->get(route('staff.lines', ['run' => 'telgoo5']))->assertOk()->assertSee('(619) 677-7775');
        $this->get(route('staff.lines', ['run' => 'bss']))->assertOk()->assertDontSee('(619) 677-7775');
    }

    /** NetworkIP may hold a number with the country code: the lookup tries 1 + the number when the 10 digits are not found. */
    public function test_the_lookup_also_tries_the_number_with_the_leading_1(): void
    {
        $this->pins['10000897'] = ['16196777775'];
        $r = app(\App\Ild\NetworkIp::class)->lookup('6196777775');
        $this->assertSame(['10000897', '16196777775'], [$r['pin'], $r['as']]);
        $none = app(\App\Ild\NetworkIp::class)->lookup('6196770000');
        $this->assertSame([null, 'NO_DATA_FOUND (7015: not found)'], [$none['pin'], $none['message']]);   // the first answer: by account
    }

    /** Integrations > NetworkIP > Look up an account: found, or NetworkIP's refusal in words (another customer's account). */
    public function test_an_account_is_looked_up_by_its_id_read_only(): void
    {
        $this->pins['20000001'] = [];
        $this->staff('admin');
        $this->post(route('staff.integrations.networkip-account'), ['account' => '20000001'])->assertRedirect(route('staff.integrations.show', 'networkip'));
        $this->get(route('staff.integrations.show', 'networkip'))->assertSee('Found: this login can see account 20000001')->assertSee('2.5');
        $this->post(route('staff.integrations.networkip-account'), ['account' => '10000897']);
        $this->get(route('staff.integrations.show', 'networkip'))->assertSee('7012: this login has no access to it (it belongs to another NetworkIP customer)');
        $this->post(route('staff.integrations.networkip-account'), ['account' => 'abc'])->assertSessionHasErrors('account');
        $this->staff('csr_manager');
        $this->post(route('staff.integrations.networkip-account'), ['account' => '20000001'])->assertForbidden();
    }

    /** 7001: the login may not use the lookup (missing permission pnrGetPinDetail) is said as such, not as "no account". */
    public function test_a_missing_permission_is_said_plainly(): void
    {
        config(['services.networkip.enabled' => false]);   // the line is made without NetworkIP
        $this->line('3055550172');
        config(['services.networkip.enabled' => true]);
        $this->deny = true;
        $before = count(Http::recorded());
        $this->staff('admin');
        $this->post(route('staff.integrations.test', 'networkip'));
        $t = \App\Integrations\IntegrationTester::last('networkip');
        $this->assertSame('Not allowed', $t['title']);
        $this->assertStringContainsString('pnrGetPinDetail', $t['detail']);
        $this->assertCount(1, collect(Http::recorded())->slice($before)->filter(fn ($x) => in_array($x[0]->data()['method'] ?? '', ['findAccountByRegisteredPhoneNumber', 'findPinByRegisteredPhoneNumber'], true)));   // no second try
    }

    /** The lifecycle (owner, Dec 10 2026): enrollment on the account; number change removes the old number; deactivation removes it; reactivation adds it back. */
    public function test_numbers_follow_the_line_through_its_life(): void
    {
        $line = $this->line('3055550180');
        $acct = $line->fresh()->ildAccount;
        $this->assertSame('3055550180', $acct->registered_msisdn);
        $create = collect(Http::recorded())->map(fn ($x) => $x[0]->data())->firstWhere('method', 'createAccount');
        $this->assertSame($line->fresh()->enrollment_id, $create['reference1']);
        $add = collect(Http::recorded())->map(fn ($x) => $x[0]->data())->firstWhere('method', 'addRegisteredPhoneNumber');
        $this->assertSame(md5('not-a-real-key3055550180'), $add['check']);   // check on the phone number

        $line->update(['msisdn' => '3055550181']);
        $this->assertSame('3055550181', $acct->fresh()->registered_msisdn);
        $rm = collect(Http::recorded())->map(fn ($x) => $x[0]->data())->firstWhere('method', 'removeRegisteredPhoneNumber');
        $this->assertSame('3055550180', $rm['phoneNumber']);

        $line->update(['status' => 'deactivated']);
        $this->assertSame([null, 'released'], [$acct->fresh()->registered_msisdn, $acct->fresh()->status]);
        $line->update(['status' => 'active']);
        $this->assertSame(['3055550181', 'active'], [$acct->fresh()->registered_msisdn, $acct->fresh()->status]);
        $this->assertSame($acct->pin, $acct->fresh()->pin);   // the same account
    }
}

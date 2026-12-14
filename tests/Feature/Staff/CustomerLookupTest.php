<?php

namespace Tests\Feature\Staff;

use App\Models\Carrier;
use App\Models\Customer;
use App\Models\Line;
use App\Models\Plan;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

/** Customer lookup (owner, Dec 9 2026): one box for every customer, BSS or Telgoo5. */
class CustomerLookupTest extends StaffTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('carriers:setup', ['--apply' => true]);
        $this->artisan('billing-codes:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-billing-codes.json'), '--apply' => true]);
        $this->artisan('carrier-plans:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-plans.json'), '--apply' => true]);
        $this->artisan('plans:load', ['file' => base_path('database/data/ecomobile-plans.json'), '--apply' => true]);
    }

    private function line(): Line
    {
        $c = Customer::create(['first_name' => 'Maria', 'last_name' => 'Lopez', 'email' => 'maria@example.test', 'address1' => '1 Main St', 'city' => 'Miami',
            'state' => 'FL', 'zip' => '33101', 'pin' => '4821', 'created_by' => 'test']);

        return Line::create(['customer_id' => $c->id, 'carrier_id' => Carrier::where('code', 'pwg')->value('id'), 'plan_id' => Plan::first()->id,
            'msisdn' => '3055550190', 'iccid' => '8901260000000001900', 'imei' => '356000000000190', 'zip' => '33101', 'status' => 'active', 'created_by' => 'test']);
    }

    public function test_every_kind_of_search_finds_the_bss_customer(): void
    {
        $line = $this->line();
        $this->staff('csr');
        $to = route('staff.lookup.show', ['customer' => $line->customer_id, 'line' => $line->id]);
        foreach (['(305) 555-0190', '8901260000000001900', '356000000000190'] as $q) {
            $this->get(route('staff.customers', ['q' => $q]))->assertRedirect(route('staff.customers.show', [$line->customer_id, 'tab' => 'lines', 'line' => $line->id]));
        }
        $this->get(route('staff.customers', ['q' => $line->customer->account_number]))->assertRedirect(route('staff.customers.show', $line->customer_id));
        $this->get(route('staff.customers', ['q' => 'maria lop']))->assertRedirect(route('staff.customers.show', $line->customer_id));
        $this->get(route('staff.customers', ['q' => 'Main St']))->assertRedirect(route('staff.customers.show', $line->customer_id));
        $this->get(route('staff.lookup', ['q' => 'Main St']))->assertRedirect(route('staff.customers', ['q' => 'Main St']));   // the old address still works

        $this->get($to)->assertRedirect(route('staff.customers.show', [$line->customer_id, 'tab' => 'lines', 'line' => $line->id]));
        $this->post(route('staff.profile.verify', $line->customer_id), ['method' => 'skipped', 'reason' => 'test look']);
        $this->get(route('staff.customers.show', [$line->customer_id, 'tab' => 'lines', 'line' => $line->id]))->assertOk()->assertSee('Maria Lopez')->assertSee('(305) 555-0190')->assertDontSee('Line page')->assertSee('Live status')->assertSee('1 line on this account');
        $this->get(route('staff.customers', ['q' => 'nobody here']))->assertOk()->assertSee('Nothing found');
    }

    public function test_a_customer_only_in_telgoo5_opens_the_telgoo5_view_with_usage_and_line_changes(): void
    {
        config(['services.telgoo5' => array_merge(config('services.telgoo5'), ['enabled' => true, 'base_url' => 'https://t5.test:8080', 'vendor_id' => 'V',
            'username' => 'u', 'password' => 'not-a-real-password', 'pin' => '0', 'agent_id' => 'eco'])]);
        Http::fake(function (HttpRequest $r) {
            if (str_ends_with($r->url(), '/authenticate')) {
                return Http::response(['msg_code' => 'RESTAPI000', 'token' => 'T']);
            }
            $ok = fn ($d) => Http::response(['msg_code' => 'RESTAPI000', 'token' => 'T2', 'data' => $d]);

            return match ($r->data()['action'] ?? '') {
                'customer_info' => $ok([['enrollment_id' => 'A9001', 'mdn' => '6196777775', 'status' => 'Active', 'carrier' => 'TMB', 'first_name' => 'JOSE',
                    'last_name' => 'DIAZ', 'plan_name' => 'EcoMobile 5GB', 'plan_start_date' => '2026-12-01', 'service_address_one' => '9 Bay Rd', 'service_city' => 'San Diego',
                    'service_state' => 'CA', 'service_zip' => '92101', 'make_model_id' => '55']]),
                'get_usage' => $ok(['total_usage' => ['data' => 2048, 'voice' => 120, 'sms' => 30, 'mms' => 2]]),
                'mdn_change' => $ok(['MDN' => '6195550000']),
                'sim_swap' => $ok([]),
                default => $ok([]),
            };
        });
        $this->staff('admin');
        // one profile for everyone: the Telgoo5 customer gets its BSS copy, flagged as run by Telgoo5, and the same profile opens
        $this->get(route('staff.customers', ['q' => '6196777775']))->assertRedirect();
        $line = \App\Models\Line::sole();
        $this->assertSame(['telgoo5', 'telgoo5', 'A9001', '6196777775', 'Jose', '92101'], [$line->managed_by, $line->customer->managed_by, $line->t5_enrollment_id, $line->msisdn,
            $line->customer->first_name, $line->customer->zip]);
        $this->assertMatchesRegularExpression('/^\d{7}$/', $line->customer->account_number);
        $this->post(route('staff.profile.verify', $line->customer), ['method' => 'skipped', 'reason' => 'test look']);
        $this->get(route('staff.customers.show', [$line->customer, 'tab' => 'lines', 'line' => $line->id]))->assertOk()->assertSee('Jose Diaz')
            ->assertSee('Run by Telgoo5')->assertSee('sent to Telgoo5')->assertSee('Number change')->assertSee('EcoMobile 5GB');
        $this->get(route('staff.telgoo5.lookup', ['q' => '6196777775']))->assertOk()->assertSee('Jose Diaz')->assertSee('2.00 GB');   // Telgoo5's own fields

        $this->post(route('staff.telgoo5.line-change'), ['number' => '6196777775', 'change' => 'wifi_on', 'reason' => 'customer asked'])->assertSessionHas('ok', 'Wi-Fi Calling is on.');
        $wfc = Http::recorded()->map(fn ($x) => $x[0]->data())->where('action', 'change_feature')->values();
        $this->assertSame(['Inactive', 'Active', '9 Bay Rd'], [$wfc[0]['feature_action'], $wfc[1]['feature_action'], $wfc[1]['address_one']]);

        $this->post(route('staff.telgoo5.line-change'), ['number' => '6196777775', 'change' => 'number', 'zip' => '92101', 'reason' => 'harassment'])
            ->assertRedirect(route('staff.customers.show', ['customer' => $line->customer_id, 'tab' => 'lines', 'line' => $line->id]));
        $this->assertSame('6195550000', $line->fresh()->msisdn);
        // a SIM swap needs a second person: asked here, refused for the one who asked, approved by another admin
        $this->post(route('staff.telgoo5.line-change'), ['number' => '6195550000', 'change' => 'sim', 'reason' => 'x x x'])->assertSessionHasErrors('change');
        $this->post(route('staff.lines.swap-request', $line), ['kind' => 'sim_swap', 'new_sim' => '8901260000000009876', 'sim_reason' => 'lost', 'reason' => 'lost phone'])
            ->assertSessionHas('ok');
        $req = \App\Models\LineRequest::sole();
        $this->post(route('staff.approvals.approve', $req))->assertSessionHasErrors('line');
        $this->assertCount(0, Http::recorded()->filter(fn ($x) => ($x[0]->data()['action'] ?? '') === 'sim_swap'));
        $second = \App\Models\User::factory()->create(['role' => 'admin', 'email' => 'second-admin@example.test']);
        $second->forceFill(['two_factor_secret' => (new \App\Staff\TwoFactor)->newSecret(), 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($second);
        $this->get(route('staff.approvals'))->assertOk()->assertSee('Approve and send')->assertSee('…9876');
        $this->post(route('staff.approvals.approve', $req))->assertSessionHas('ok');
        $this->assertSame('done', $req->fresh()->status);
        $swap = Http::recorded()->map(fn ($x) => $x[0]->data())->firstWhere('action', 'sim_swap');
        $this->assertSame(['8901260000000009876', 'LOST_BY_CUSTOMER', '55', 'eco', 'N'], [$swap['new_esn'], $swap['change_reason_process'], $swap['model_id'], $swap['store_id'], $swap['is_esim_swap']]);
    }

    public function test_csr_sees_the_telgoo5_view_without_the_money_and_change_forms(): void
    {
        config(['services.telgoo5' => array_merge(config('services.telgoo5'), ['enabled' => true, 'base_url' => 'https://t5.test:8080', 'vendor_id' => 'V',
            'username' => 'u', 'password' => 'not-a-real-password', 'pin' => '0', 'agent_id' => 'eco'])]);
        Http::fake(fn ($r) => str_ends_with($r->url(), '/authenticate') ? Http::response(['msg_code' => 'RESTAPI000', 'token' => 'T'])
            : Http::response(['msg_code' => 'RESTAPI000', 'token' => 'T2', 'data' => [['enrollment_id' => 'A9001', 'mdn' => '6196777775', 'status' => 'Active', 'carrier' => 'TMB']]]));
        $this->staff('csr');
        $this->get(route('staff.telgoo5.lookup', ['q' => '6196777775']))->assertOk()->assertDontSee('Give a top-up')->assertDontSee('MDN change');
        $this->post(route('staff.telgoo5.line-change'), ['number' => '6196777775', 'change' => 'wifi_off', 'reason' => 'x x x'])->assertForbidden();
    }
}

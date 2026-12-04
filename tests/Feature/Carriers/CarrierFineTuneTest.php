<?php

namespace Tests\Feature\Carriers;

use App\Models\Carrier;
use App\Models\CarrierBillingCode;
use App\Models\CarrierPlan;
use App\Models\SupplierCall;
use Tests\Feature\Staff\StaffTestCase;

class CarrierFineTuneTest extends StaffTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('carriers:setup', ['--apply' => true]);
        $this->artisan('billing-codes:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-billing-codes.json'), '--apply' => true]);
        $this->artisan('carrier-plans:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-plans.json'), '--apply' => true]);
        $this->artisan('plans:load', ['file' => base_path('database/data/ecomobile-plans.json'), '--apply' => true]);
    }

    public function test_billing_code_rules_are_data_and_estimate_a_line(): void
    {
        $g01 = CarrierBillingCode::where('code', 'G01POOL500')->sole();
        $this->assertSame([true, 'shared', 'unlimited', 'shared', 500, 5000], [$g01->pooled, $g01->talk_mode, $g01->text_mode, $g01->data_mode, $g01->shared_units, $g01->shared_overage_micros]);
        $this->assertSame(300, $g01->estimate(126, 385, 0)['cents']);
        $this->assertSame(325, $g01->estimate(500, 0, 50)['cents']);                    // 50 units over × $0.005 = $0.25
        $this->assertSame('Pooled · voice + data 500 units, then $0.005 · text unlimited', $g01->summary());

        $m01 = CarrierBillingCode::where('code', 'M01CASUAL')->sole();
        $this->assertSame(319, $m01->estimate(126, 385, 0)['cents']);                    // $0.90 + 126 × $0.009 + 385 × $0.003
        $m05 = CarrierBillingCode::where('code', 'M05825POOL')->sole();
        $this->assertSame(['unlimited', 'unlimited', 'included', 2048, 10000], [$m05->talk_mode, $m05->text_mode, $m05->data_mode, $m05->data_included, $m05->rate_mb_micros]);
        $this->assertSame(925, $m05->estimate(3000, 3000, 2148)['cents']);               // $8.25 + 100 MB over × $0.01
        $m03 = CarrierBillingCode::where('code', 'M03POOLVDU')->sole();
        $this->assertSame([800, 650], [$m03->min_arpu_cents, $m03->shared_units]);                // one PWG code per tier

        $this->staff('csr');
        $this->get("/carriers/pwg/billing-codes/{$g01->id}?minutes=500&texts=0&mb=50")->assertOk()
            ->assertSee('Pooled: lines on this code share the allowance')->assertSee('500 units (minutes + MB), then $0.005 a unit')
            ->assertSee('Shared allowance')->assertSee('$3.25 a month');
        $this->get("/carriers/pwg/billing-codes/{$m05->id}")->assertSee('2 GB, then $0.01 an MB')->assertSee('Included amount');
    }

    public function test_admin_edits_rules_per_service(): void
    {
        $code = CarrierBillingCode::where('code', 'M04SUSPEND')->sole();
        $this->staff('admin');
        $base = ['code' => 'M04SUSPEND', 'name' => 'Option 4', 'status' => 'live', 'rules' => 'standby'];
        $this->post("/carriers/pwg/billing-codes/{$code->id}", $base + ['talk_mode' => 'per_use', 'text_mode' => 'included', 'text_included' => '100',
            'data_mode' => 'none', 'rate_minute' => '0.02', 'rate_text' => '0.005'])->assertRedirect()->assertSessionHasNoErrors();
        $c = $code->fresh();
        $this->assertSame(['per_use', 'included', 100, 'none', 20000, 5000, false], [$c->talk_mode, $c->text_mode, $c->text_included, $c->data_mode, $c->rate_minute_micros, $c->rate_text_micros, $c->pooled]);
        $this->assertSame(120, $c->estimate(10, 200, 5)['cents']);                     // $0.50 + 10 × $0.02 + 100 over × $0.005

        $this->post("/carriers/pwg/billing-codes/{$code->id}", $base + ['talk_mode' => 'shared', 'text_mode' => 'unlimited', 'data_mode' => 'shared'])
            ->assertSessionHasErrors('shared_units');
        $this->post("/carriers/pwg/billing-codes/{$code->id}", $base + ['talk_mode' => 'included', 'text_mode' => 'unlimited', 'data_mode' => 'none'])
            ->assertSessionHasErrors('talk_included');
    }

    public function test_contacts_functions_by_area_and_last_call(): void
    {
        $pwg = Carrier::where('code', 'pwg')->sole();
        SupplierCall::create(['supplier' => 'pwg', 'operation' => 'QuerySIM', 'transaction_id' => 't-1', 'state_changing' => false,
            'outcome' => 'success', 'duration_ms' => 210, 'created_at' => now()]);
        $this->staff('admin');
        $this->post('/carriers/pwg/contacts', ['contacts' => [
            ['role' => 'Support', 'name' => 'PWG support', 'email' => 'support@example.test', 'phone' => '555-0100'],
            ['role' => '', 'name' => '', 'email' => '', 'phone' => ''],
        ]])->assertRedirect();
        $this->assertCount(1, $pwg->fresh()->contacts);

        $this->get('/carriers/pwg')->assertOk()->assertSee('PWG support')->assertSee('Lookups')->assertSee('Line changes')
            ->assertSee('Is the SIM valid, free')->assertSee('live')->assertSee('Not built yet')->assertSee('not tested')->assertSee('Recent calls')->assertSee('QuerySIM');

        $this->post('/carriers/pwg/functions/deactivate', ['enabled' => 1])->assertSessionHasErrors('function');   // not built for PWG
        $this->post('/carriers/pwg/contacts', ['contacts' => [['name' => 'x', 'email' => 'not-an-email']]])->assertSessionHasErrors('contacts.0.email');
    }

    public function test_carrier_plans_list_and_page(): void
    {
        $this->staff('csr');
        $this->get('/carriers/pwg/plans')->assertOk()->assertSee('Service Plan')->assertSee('128 Kbps after 1,024 MB')->assertSee('ECO-1GB')->assertSee('not used');
        $this->get('/carriers/pwg/plans?used=yes')->assertSee('511')->assertDontSee('Suspend Plan');
        $this->get('/carriers/pwg/plans?used=no')->assertSee('Suspend Plan')->assertDontSee('1GB-Talk Text Data');

        $p = CarrierPlan::where('code', '511')->sole();
        $this->get("/carriers/pwg/plans/{$p->id}")->assertForbidden();   // the plan page is admin (it holds the edit form)
        $this->staff('admin', ['email' => 'boss@example.test']);
        $this->get("/carriers/pwg/plans/{$p->id}")->assertOk()->assertSee('As PWG has it')->assertSee('Wifi calling')
            ->assertSee('EcoMobile plans on it')->assertSee('ECO-1GB')->assertSee('Edit PWG settings');
    }
}

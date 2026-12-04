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
        $this->assertSame([true, 'units', 500, 5000], [$g01->pooled, $g01->unit, $g01->included_units, $g01->overage_micros]);
        $this->assertSame(300, $g01->estimate(126, 385, 0)['cents']);
        $this->assertSame(325, $g01->estimate(500, 0, 50)['cents']);                    // 50 units over × $0.005 = $0.25

        $m01 = CarrierBillingCode::where('code', 'M01CASUAL')->sole();
        $this->assertSame(319, $m01->estimate(126, 385, 0)['cents']);                    // $0.90 + 126 × $0.009 + 385 × $0.003
        $m03 = CarrierBillingCode::where('code', 'M03POOLVDU')->sole();
        $this->assertSame([800, 4, 2650], [$m03->min_arpu_cents, count($m03->tiers), $m03->tiers[3]['mrc_cents']]);

        $this->staff('csr');
        $this->get("/carriers/pwg/billing-codes/{$g01->id}?minutes=500&texts=0&mb=50")->assertOk()
            ->assertSee('Pooled: lines on this code share the allowance')->assertSee('500 units per line, pooled')->assertSee('$3.25 a month');
        $this->get("/carriers/pwg/billing-codes/{$m03->id}")->assertSee('Tiers (EcoMobile chooses)')->assertSee('$26.50')->assertSee('$8.00 average');
    }

    public function test_admin_edits_rule_fields(): void
    {
        $code = CarrierBillingCode::where('code', 'M04SUSPEND')->sole();
        $this->staff('admin');
        $this->post("/carriers/pwg/billing-codes/{$code->id}", ['code' => 'M04SUSPEND', 'name' => 'Option 4', 'status' => 'live', 'unit' => '',
            'rate_minute' => '0.02', 'rate_text' => '0.005', 'rate_mb' => '0.03', 'rules' => 'standby'])->assertRedirect();
        $this->assertSame([20000, 5000, 30000, false], [$code->fresh()->rate_minute_micros, $code->fresh()->rate_text_micros, $code->fresh()->rate_mb_micros, $code->fresh()->pooled]);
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
            ->assertSee('Is the SIM valid, free')->assertSee('live')->assertSee('not built')->assertSee('Recent calls')->assertSee('QuerySIM');

        $this->post('/carriers/pwg/functions/activate', ['enabled' => 1])->assertSessionHasErrors('function');   // not built for PWG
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

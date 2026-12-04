<?php

namespace Tests\Feature\Carriers;

use App\Models\Carrier;
use App\Models\CarrierBillingCode;
use Tests\Feature\Staff\StaffTestCase;

class BillingCodesTest extends StaffTestCase
{
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('carriers:setup', ['--apply' => true]);
        $this->file = base_path('database/data/pwg-billing-codes.json');
    }

    private function pwg(): Carrier
    {
        return Carrier::where('code', 'pwg')->sole();
    }

    public function test_pwg_billing_codes_load_after_a_dry_run_and_again_changes_nothing(): void
    {
        $this->artisan('billing-codes:load', ['carrier' => 'pwg', 'file' => $this->file])->expectsOutputToContain('DRY RUN')->assertSuccessful();
        $this->assertSame(0, CarrierBillingCode::count());

        $this->artisan('billing-codes:load', ['carrier' => 'pwg', 'file' => $this->file, '--apply' => true])->assertSuccessful();
        $this->assertSame(10, CarrierBillingCode::count());
        $codes = CarrierBillingCode::orderBy('code')->get()->mapWithKeys(fn ($c) => [$c->code => $c->costOn()])->all();
        $this->assertSame(90, $codes['M01CASUAL']);
        $this->assertSame(825, $codes['M05825POOL']);
        $this->assertSame(2500, $codes['G05POOL10000']);

        $this->artisan('billing-codes:load', ['carrier' => 'pwg', 'file' => $this->file, '--apply' => true])->expectsOutputToContain('unchanged')->assertSuccessful();
        $this->assertSame(10, \App\Models\CarrierBillingCodeCost::count());
    }

    public function test_admin_changes_a_rate_with_history_and_cannot_retire_a_code_a_plan_uses(): void
    {
        $this->artisan('billing-codes:load', ['carrier' => 'pwg', 'file' => $this->file, '--apply' => true]);
        $this->staff('admin');
        $this->get('/carriers/pwg/billing-codes')->assertOk()->assertSee('M05825POOL')->assertSee('$8.25')->assertSee('Pooled · voice + data 500 units, then $0.005 · text unlimited')->assertSee('Pooled · voice unlimited · text unlimited · data 2 GB, then $0.01 an MB');

        $a = CarrierBillingCode::where('code', 'M05825POOL')->sole();
        $this->post("/carriers/pwg/billing-codes/{$a->id}/cost", ['monthly' => '7.95', 'effective_from' => now()->addMonth()->toDateString(), 'note' => 'new rate sheet'])->assertRedirect();
        $this->assertSame(825, $a->costOn());
        $this->assertSame(795, $a->costOn(now()->addMonths(2)->toDateString()));

        \App\Models\CarrierPlan::create(['carrier_id' => $this->pwg()->id, 'code' => '511', 'name' => 'x', 'status' => 'live', 'billing_code_id' => $a->id]);
        $this->post("/carriers/pwg/billing-codes/{$a->id}", ['code' => 'M05825POOL', 'name' => 'MRC $8.25', 'status' => 'retired'])->assertSessionHasErrors('status');
        $this->get('/carriers/pwg/billing-codes')->assertSee('511');

        $this->post("/carriers/pwg/billing-codes/{$a->id}", ['code' => 'm05825pool', 'name' => 'MRC $8.25', 'status' => 'live', 'rules' => 'Pooled data'])->assertRedirect();
        $this->assertSame('Pooled data', $a->fresh()->rules);
        $this->post('/carriers/pwg/billing-codes', ['code' => 'M05825POOL', 'name' => 'dup', 'status' => 'live', 'monthly' => '1'])->assertSessionHasErrors('code');
    }

    public function test_csr_can_view_but_not_change(): void
    {
        $this->artisan('billing-codes:load', ['carrier' => 'pwg', 'file' => $this->file, '--apply' => true]);
        $this->staff('csr');
        $this->get('/carriers/pwg/billing-codes')->assertOk()->assertDontSee('Add a billing code');
        $id = CarrierBillingCode::value('id');
        $this->post("/carriers/pwg/billing-codes/{$id}/cost", ['monthly' => '1', 'effective_from' => now()->toDateString()])->assertForbidden();
    }

    public function test_pwg_plans_list_shows_each_plans_billing_code(): void
    {
        $this->artisan('billing-codes:load', ['carrier' => 'pwg', 'file' => $this->file, '--apply' => true]);
        $code = CarrierBillingCode::where('code', 'G01POOL500')->sole();
        \App\Models\CarrierPlan::create(['carrier_id' => $this->pwg()->id, 'code' => '511', 'name' => 'x', 'status' => 'live', 'billing_code_id' => $code->id]);
        $this->staff('admin');
        $this->get('/carriers/pwg/plans')->assertSee('Billing code')->assertSee('G01POOL500')->assertSee('$3.00');
    }
}

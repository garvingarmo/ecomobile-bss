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
        $this->assertNull($this->pwg()->defaultBillingCode());

        $this->artisan('billing-codes:load', ['carrier' => 'pwg', 'file' => $this->file, '--apply' => true])->expectsOutputToContain('unchanged')->assertSuccessful();
        $this->assertSame(10, \App\Models\CarrierBillingCodeCost::count());
    }

    public function test_admin_sets_the_default_changes_a_rate_and_keeps_history(): void
    {
        $this->artisan('billing-codes:load', ['carrier' => 'pwg', 'file' => $this->file, '--apply' => true]);
        $this->staff('admin');
        $this->get('/carriers/pwg/billing-codes')->assertOk()->assertSee('M05825POOL')->assertSee('$8.25')->assertSee('No default code yet');

        $a = CarrierBillingCode::where('code', 'M05825POOL')->sole();
        $b = CarrierBillingCode::where('code', 'M03POOLVDU')->sole();
        $this->post("/carriers/pwg/billing-codes/{$a->id}/default")->assertRedirect();
        $this->post("/carriers/pwg/billing-codes/{$b->id}/default")->assertRedirect();
        $this->assertSame('M03POOLVDU', $this->pwg()->defaultBillingCode()->code);   // only one default
        $this->assertFalse($a->fresh()->is_default);

        $this->post("/carriers/pwg/billing-codes/{$a->id}/cost", ['monthly' => '7.95', 'effective_from' => now()->addMonth()->toDateString(), 'note' => 'new rate sheet'])->assertRedirect();
        $this->assertSame(825, $a->costOn());
        $this->assertSame(795, $a->costOn(now()->addMonths(2)->toDateString()));

        $this->post("/carriers/pwg/billing-codes/{$b->id}", ['code' => 'M03POOLVDU', 'name' => 'Option 3', 'status' => 'retired'])->assertSessionHasErrors('status');
        $this->post("/carriers/pwg/billing-codes/{$a->id}", ['code' => 'm05825pool', 'name' => 'MRC $8.25', 'status' => 'live', 'rules' => 'Pooled data'])->assertRedirect();
        $this->assertSame('Pooled data', $a->fresh()->rules);
        $this->post('/carriers/pwg/billing-codes', ['code' => 'M05825POOL', 'name' => 'dup', 'status' => 'live', 'monthly' => '1'])->assertSessionHasErrors('code');
        $this->get('/carriers/pwg/billing-codes')->assertSee('Default for new lines');
    }

    public function test_csr_can_view_but_not_change(): void
    {
        $this->artisan('billing-codes:load', ['carrier' => 'pwg', 'file' => $this->file, '--apply' => true]);
        $this->staff('csr');
        $this->get('/carriers/pwg/billing-codes')->assertOk()->assertDontSee('Make default');
        $id = CarrierBillingCode::value('id');
        $this->post("/carriers/pwg/billing-codes/{$id}/default")->assertForbidden();
    }

    public function test_pwg_plans_show_cost_per_line(): void
    {
        $this->artisan('carrier-plans:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-plans.json'), '--apply' => true]);
        $this->staff('admin');
        $this->get('/carriers/pwg/plans')->assertSee('per line');
    }
}

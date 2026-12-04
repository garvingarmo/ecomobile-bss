<?php

namespace Tests\Feature\Staff;

use App\Models\CarrierBillingCode;

class LayoutTest extends StaffTestCase
{
    public function test_side_menu_shows_each_role_its_pages(): void
    {
        $this->staff('admin');
        $this->get('/')->assertOk()->assertSee('side-nav', false)->assertSee('Catalog')->assertSee('Settings')->assertSee('Tax rules');
        $this->post('/logout');

        $this->staff('inventory', ['email' => 'inv@example.test']);
        $this->get('/')->assertOk()->assertSee('Inventory')->assertDontSee('>Settings<', false)->assertDontSee('>Plans<', false)->assertDontSee('>Catalog<', false);
    }

    public function test_billing_code_has_its_own_page(): void
    {
        $this->artisan('carriers:setup', ['--apply' => true]);
        $this->artisan('billing-codes:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-billing-codes.json'), '--apply' => true]);
        $code = CarrierBillingCode::where('code', 'G01POOL500')->sole();

        $this->staff('csr');
        $this->get('/carriers/pwg/billing-codes')->assertOk()->assertSee(route('staff.carriers.billing-codes.show', ['carrier' => 'pwg', 'code' => $code->id]), false);
        $this->get("/carriers/pwg/billing-codes/{$code->id}")->assertOk()->assertSee('Government Program Pooled Rate Plan')->assertSee('$3.00')->assertDontSee('Set rate');
        $this->get('/carriers/321/billing-codes/'.$code->id)->assertNotFound();
    }
}

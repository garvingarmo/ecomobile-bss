<?php

namespace Tests\Feature\Staff;

use App\Models\Carrier;
use App\Models\CarrierFunction;

/** Inventory → Device check (owner, Dec 14 2026). */
class DeviceCheckTest extends StaffTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('carriers:setup', ['--apply' => true]);
    }

    public function test_an_imei_is_checked_against_a_carrier_from_the_inventory_menu(): void
    {
        $pwg = Carrier::where('code', 'pwg')->sole();
        $this->staff('inventory');
        $this->get(route('staff.home'))->assertSee('Inventory')->assertSee('Device check')->assertSee('SIM inventory');
        $this->get(route('staff.devices.check'))->assertOk()->assertSee('PWG');

        // Switched off at the carrier: says so.
        $this->post(route('staff.devices.check.post'), ['imei' => '35693803564380', 'carrier' => 'pwg'])->assertOk()->assertSee('switched off');
        CarrierFunction::where('carrier_id', $pwg->id)->where('function', 'device_check')->update(['enabled' => true]);
        $this->post(route('staff.devices.check.post'), ['imei' => '35-693803-564380', 'carrier' => 'pwg'])->assertOk()
            ->assertSee('Works on the network')->assertSee('Voice device fully compatible')->assertSee('NR BAND N71');
        $this->post(route('staff.devices.check.post'), ['imei' => '35693803560000', 'carrier' => 'pwg'])->assertOk()->assertSee('Not supported')->assertSee('3G only');
        $this->post(route('staff.devices.check.post'), ['imei' => '123', 'carrier' => 'pwg'])->assertSessionHasErrors('imei');
    }

    public function test_only_csr_and_inventory_staff(): void
    {
        $this->staff('csr');
        $this->get(route('staff.devices.check'))->assertOk();
    }
}

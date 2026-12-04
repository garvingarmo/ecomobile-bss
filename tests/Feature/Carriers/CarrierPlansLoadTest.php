<?php

namespace Tests\Feature\Carriers;

use App\Models\CarrierPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CarrierPlansLoadTest extends TestCase
{
    use RefreshDatabase;

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('carriers:setup', ['--apply' => true]);
        $this->artisan('billing-codes:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-billing-codes.json'), '--apply' => true]);
        // The real file, with a billing code for 511 (the owner names 511's code; until then the file leaves it empty).
        $json = json_decode(file_get_contents(base_path('database/data/pwg-plans.json')), true);
        $json['plans'][0]['values']['billing_code'] = 'M05825POOL';
        $this->file = tempnam(sys_get_temp_dir(), 'plans');
        file_put_contents($this->file, json_encode($json));
    }

    public function test_the_pwg_plan_file_loads_plan_511_after_a_dry_run(): void
    {
        $this->artisan('carrier-plans:load', ['carrier' => 'pwg', 'file' => $this->file])
            ->expectsOutputToContain('DRY RUN')->assertSuccessful();
        $this->assertSame(0, CarrierPlan::count());

        $this->artisan('carrier-plans:load', ['carrier' => 'pwg', 'file' => $this->file, '--apply' => true])->assertSuccessful();
        $this->assertSame(['511', '888'], CarrierPlan::orderBy('code')->pluck('code')->all());
        $p = CarrierPlan::where('code', '511')->sole();
        $this->assertSame(['511', 'live', 30000, 1024, 20000, 30, 0, null], [$p->code, $p->status, $p->data_mb, $p->high_speed_mb, $p->talk_minutes, $p->validity_days, $p->hotspot_mb, $p->costOn()]);
        $this->assertSame('All Countries', $p->raw['values']['international_distance']);
        $this->assertSame('M05825POOL', $p->billingCode->code);
        $this->assertFalse($p->raw['values']['video_compression']);

        // Loading again changes nothing and adds no second cost.
        $this->artisan('carrier-plans:load', ['carrier' => 'pwg', 'file' => $this->file, '--apply' => true])
            ->expectsOutputToContain('unchanged')->assertSuccessful();
        $this->assertSame([2, 0], [CarrierPlan::count(), $p->costs()->count()]);
    }

    public function test_the_committed_file_puts_511_on_g01pool500(): void
    {
        $this->artisan('carrier-plans:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-plans.json'), '--apply' => true])->assertSuccessful();
        $this->assertSame('G01POOL500', CarrierPlan::where('code', '511')->sole()->billingCode->code);
        $suspend = CarrierPlan::where('code', '888')->sole();
        $this->assertSame(['unconfirmed', 'M04SUSPEND', 1, 0, 0], [$suspend->status, $suspend->billingCode->code, $suspend->talk_minutes, $suspend->texts, $suspend->data_mb]);
    }

    public function test_a_wrong_value_is_refused_and_nothing_else_breaks(): void
    {
        $json = json_decode(file_get_contents($this->file), true);
        $json['plans'][0]['values']['web_shield'] = 'extreme';
        $path = tempnam(sys_get_temp_dir(), 'plans');
        file_put_contents($path, json_encode($json));

        $this->artisan('carrier-plans:load', ['carrier' => 'pwg', 'file' => $path, '--apply' => true])
            ->expectsOutputToContain('Plan #1 (511)')->assertFailed();
        $this->assertSame(0, CarrierPlan::count());
        $this->artisan('carrier-plans:load', ['carrier' => '321', 'file' => $this->file])->expectsOutputToContain('no plan format')->assertFailed();
    }
}

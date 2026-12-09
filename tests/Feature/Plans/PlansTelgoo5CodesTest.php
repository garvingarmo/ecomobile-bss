<?php

namespace Tests\Feature\Plans;

use App\Models\Plan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PlansTelgoo5CodesTest extends TestCase
{
    use RefreshDatabase;

    public function test_codes_are_set_by_portal_plan_id_only_with_apply_and_held_plans_are_left_out(): void
    {
        $this->artisan('carriers:setup', ['--apply' => true]);
        $this->artisan('billing-codes:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-billing-codes.json'), '--apply' => true]);
        $this->artisan('carrier-plans:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-plans.json'), '--apply' => true]);
        $this->artisan('plans:load', ['file' => base_path('database/data/ecomobile-plans.json'), '--apply' => true]);
        $one = Plan::where('code', 'ECO-1GB')->sole();
        $one->update(['portal_plan_id' => '100103']);
        $held = Plan::create(array_merge($one->replicate()->only($one->getFillable()), ['code' => 'ECO-10GB', 'portal_plan_id' => '100097', 't5_plan_code' => null]));

        $this->artisan('plans:telgoo5-codes')->expectsOutputToContain('Would set: 1 plan(s).')->assertSuccessful();
        $this->assertNull($one->fresh()->t5_plan_code);   // dry run

        $this->artisan('plans:telgoo5-codes', ['--apply' => true])->expectsOutputToContain('Saved: 1 plan(s).')->assertSuccessful();
        $this->assertSame(['103', null], [$one->fresh()->t5_plan_code, $held->fresh()->t5_plan_code]);
    }

    public function test_the_portal_plans_load_active_sold_through_telgoo5_and_the_plan_service_keeps_both_ids(): void
    {
        $this->artisan('carriers:setup', ['--apply' => true]);
        $this->artisan('billing-codes:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-billing-codes.json'), '--apply' => true]);
        $this->artisan('carrier-plans:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-plans.json'), '--apply' => true]);
        $this->artisan('plans:load', ['file' => base_path('database/data/ecomobile-plans.json'), '--apply' => true]);
        $this->artisan('plans:load', ['file' => base_path('database/data/portal-plans.json'), '--apply' => true])->assertSuccessful();

        $this->assertSame(10, Plan::where('status', 'active')->count());
        $this->assertSame(['100103', '103'], [Plan::where('code', 'ECO-1GB')->value('portal_plan_id'), Plan::where('code', 'ECO-1GB')->value('t5_plan_code')]);
        $five = Plan::where('code', 'ECO-5GB')->sole();
        $this->assertSame(['100098', '98', []], [$five->portal_plan_id, $five->t5_plan_code, app(\App\Plans\PlanService::class)->problems($five)]);
        $this->assertNull(Plan::where('portal_plan_id', '100097')->first());   // held plans are not loaded

        // a plan without a carrier and without a Telgoo5 code cannot be sold
        $five->update(['t5_plan_code' => null]);
        $this->assertNotSame([], app(\App\Plans\PlanService::class)->problems($five->fresh()));
        // a copy does not take the portal plan ID (it is unique)
        $copy = app(\App\Plans\PlanService::class)->clone($five->fresh(), 'ECO-5GB-B', 'test', 'copy');
        $this->assertNull($copy->portal_plan_id);
    }
}

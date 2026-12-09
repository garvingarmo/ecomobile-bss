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
}

<?php

namespace Tests\Feature\Plans;

use App\Models\Carrier;
use App\Models\CarrierPlan;
use App\Models\Plan;
use App\Plans\PlanService;
use Tests\Feature\Staff\StaffTestCase;

abstract class PlanTestCase extends StaffTestCase
{
    protected PlanService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('carriers:setup', ['--apply' => true]);
        $this->svc = app(PlanService::class);
    }

    protected function carrierPlan(string $carrier = 'pwg', string $code = '1910', string $status = 'live'): CarrierPlan
    {
        return CarrierPlan::firstOrCreate(['carrier_id' => Carrier::where('code', $carrier)->value('id'), 'code' => $code],
            ['name' => "Carrier plan {$code}", 'status' => $status]);
    }

    protected function plan(array $attrs = []): Plan
    {
        return $this->svc->create($attrs + [
            'code' => 'ECO-10', 'internal_name' => '$10 plan', 'name' => '$10 Plan', 'plan_type' => 'talk_text_data',
            'service_type' => 'prepaid', 'account_type' => 'single', 'group' => 'regular', 'display_order' => 10,
            'max_lines' => 1, 'networks' => ['tmo'], 'cycle_type' => 'days', 'cycle_days' => 30, 'channels' => ['portal'],
            'esim_allowed' => true, 'physical_allowed' => true, 'data_mb' => 5120, 'unlimited_talk' => true, 'unlimited_text' => true,
        ], 'test', 'creating');
    }

    /** An active plan with a price and a PWG mapping (eSIM route). */
    protected function sellable(array $attrs = [], int $price = 1000): Plan
    {
        $plan = $this->plan($attrs);
        $this->svc->setPrice($plan, ['price' => $price, 'activation_fee' => 500], null, 'next_renewal', 'test', 'price');
        $this->svc->addMapping($plan, $this->carrierPlan(), ['esim_route' => true], 'test', 'map');
        $this->svc->setStatus($plan, 'active', 'test', 'go live');

        return $plan->fresh();
    }
}

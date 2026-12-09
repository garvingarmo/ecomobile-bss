<?php

namespace Tests\Feature\Plans;

use App\Models\Plan;
use App\Models\PlanChange;
use App\Plans\PlanPricing;
use Tests\Feature\Staff\StaffTestCase;

/** Bulk edit on the Plans page (owner, Dec 9 2026): preview first, apply only what was previewed, every change in history. */
class PlanBulkEditTest extends StaffTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('carriers:setup', ['--apply' => true]);
        $this->artisan('billing-codes:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-billing-codes.json'), '--apply' => true]);
        $this->artisan('carrier-plans:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-plans.json'), '--apply' => true]);
        $this->artisan('plans:load', ['file' => base_path('database/data/ecomobile-plans.json'), '--apply' => true]);
        $this->artisan('plans:load', ['file' => base_path('database/data/portal-plans.json'), '--apply' => true]);
    }

    private function form(array $over = []): array
    {
        return array_merge(['codes' => ['ECO-2GB', 'ECO-5GB'], 'channels_add' => ['activate'], 'switch' => ['allow_port_in' => '0'],
            'price_mode' => 'change', 'price' => '1', 'existing_lines' => 'next_renewal', 'hotspot' => 'mb', 'hotspot_mb' => '2048',
            'reason' => 'Self-activation and prices'], $over);
    }

    public function test_preview_saves_nothing_and_apply_changes_every_ticked_plan_with_history(): void
    {
        $this->staff('admin');
        $this->get(route('staff.plans.bulk', ['codes' => ['ECO-2GB', 'ECO-5GB']]))->assertOk()->assertSee('ECO-2GB');

        $page = $this->post(route('staff.plans.bulk'), $this->form())->assertOk()
            ->assertSee('Price: $15.00 → $16.00 (existing lines at their next renewal)')->assertSee('Sold for port-ins: no')->assertSee('Hotspot: 2,048 MB');
        $this->assertFalse((bool) Plan::where('code', 'ECO-2GB')->value('allow_port_in') === false);   // nothing saved yet
        preg_match('/name="previewed" value="([a-f0-9]+)"/', $page->getContent(), $m);

        // changed after the preview: previewed again, not applied
        $this->post(route('staff.plans.bulk'), $this->form(['price' => '5', 'confirm' => '1', 'previewed' => $m[1]]))->assertOk()->assertSee('Preview');
        $this->assertSame(1500, app(PlanPricing::class)->current(Plan::where('code', 'ECO-2GB')->sole())['price']);

        $this->post(route('staff.plans.bulk'), $this->form(['confirm' => '1', 'previewed' => $m[1]]))->assertRedirect(route('staff.plans'))->assertSessionHas('ok', '2 plan(s) changed.');
        foreach (['ECO-2GB' => 1600, 'ECO-5GB' => 2100] as $code => $cents) {
            $p = Plan::where('code', $code)->sole();
            $this->assertSame([$cents, false, 2048, true], [app(PlanPricing::class)->current($p)['price'], $p->allow_port_in, $p->hotspot_mb, in_array('activate', $p->channels, true)]);
            $this->assertTrue(PlanChange::where('plan_id', $p->id)->where('reason', 'Self-activation and prices (bulk edit)')->exists());
        }
        $this->assertSame(1000, app(PlanPricing::class)->current(Plan::where('code', 'ECO-1GB')->sole())['price']);   // not ticked: unchanged
    }

    public function test_a_plan_that_cannot_be_activated_is_shown_and_left_unchanged(): void
    {
        $this->staff('admin');
        Plan::where('code', 'ECO-2GB')->update(['status' => 'draft', 't5_plan_code' => null]);
        $in = ['codes' => ['ECO-2GB', 'ECO-5GB'], 'status' => 'active', 'switch' => ['allow_new' => '0'], 'reason' => 'Reactivate both'];
        $page = $this->post(route('staff.plans.bulk'), $in)->assertOk()->assertSee('Not changed: No carrier mapping');
        preg_match('/name="previewed" value="([a-f0-9]+)"/', $page->getContent(), $m);
        $this->post(route('staff.plans.bulk'), $in + ['confirm' => '1', 'previewed' => $m[1]])->assertSessionHasErrors('codes');
        $this->assertSame(['draft', true], [Plan::where('code', 'ECO-2GB')->value('status'), (bool) Plan::where('code', 'ECO-2GB')->value('allow_new')]);
        $this->assertFalse((bool) Plan::where('code', 'ECO-5GB')->value('allow_new'));
    }

    public function test_only_admin_can_bulk_edit(): void
    {
        $this->staff('csr');
        $this->get(route('staff.plans.bulk', ['codes' => ['ECO-2GB']]))->assertForbidden();
    }
}

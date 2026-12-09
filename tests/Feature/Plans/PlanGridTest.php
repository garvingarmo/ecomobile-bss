<?php

namespace Tests\Feature\Plans;

use App\Models\Plan;
use App\Models\PlanChange;
use App\Plans\PlanGrid;
use App\Plans\PlanPricing;
use Tests\Feature\Staff\StaffTestCase;

/** The Plans grid (owner, Dec 9 2026): edit cells, Save; only changed cells saved, plan by plan, never over someone else's change. */
class PlanGridTest extends StaffTestCase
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

    /** The row as the page sends it, with changes. */
    private function row(string $code, array $changes = []): array
    {
        $p = Plan::where('code', $code)->sole();
        $g = app(PlanGrid::class);

        return array_merge($g->values($p), ['_v' => $g->version($p)], $changes);
    }

    public function test_the_grid_shows_the_plans_and_saves_only_changed_cells_with_history(): void
    {
        $this->staff('admin');
        $this->get(route('staff.plans.grid', ['network' => 'tmo', 'kind' => 'plan']))->assertOk()->assertSee('ECO-5GB')->assertSee('name="rows[ECO-5GB][ch_activate]"', false);

        $this->post(route('staff.plans.grid'), ['existing_lines' => 'next_renewal', 'reason' => 'add Self-activation', 'rows' => [
            'ECO-2GB' => $this->row('ECO-2GB', ['ch_activate' => '1', 'price' => '16.00']),
            'ECO-5GB' => $this->row('ECO-5GB', ['ch_activate' => '1', 'hotspot_mb' => '1024', 'allow_port_in' => '0']),
            'ECO-15GB' => $this->row('ECO-15GB'),   // sent, nothing changed
        ]])->assertRedirect()->assertSessionHas('ok');

        $two = Plan::where('code', 'ECO-2GB')->sole();
        $five = Plan::where('code', 'ECO-5GB')->sole();
        $this->assertSame([true, 1600], [in_array('activate', $two->channels, true), app(PlanPricing::class)->current($two)['price']]);
        $this->assertSame([true, 1024, false, 2000], [in_array('activate', $five->channels, true), $five->hotspot_mb, $five->allow_port_in, app(PlanPricing::class)->current($five)['price']]);
        $this->assertTrue(PlanChange::where('plan_id', $five->id)->where('reason', 'add Self-activation (grid)')->exists());
        $this->assertFalse(PlanChange::where('plan_id', Plan::where('code', 'ECO-15GB')->value('id'))->where('reason', 'like', '%(grid)')->exists());
    }

    public function test_a_plan_changed_by_someone_else_since_the_grid_opened_is_skipped(): void
    {
        $this->staff('admin');
        $row = $this->row('ECO-5GB', ['name' => 'Mine']);
        Plan::where('code', 'ECO-5GB')->update(['name' => 'Someone else\'s']);   // changed meanwhile
        $this->post(route('staff.plans.grid'), ['existing_lines' => 'next_renewal', 'reason' => 'rename it', 'rows' => ['ECO-5GB' => $row]])
            ->assertSessionHasErrors('grid');
        $this->assertSame('Someone else\'s', Plan::where('code', 'ECO-5GB')->value('name'));
    }

    public function test_a_row_that_cannot_be_saved_is_left_whole_and_the_others_are_saved(): void
    {
        $this->staff('admin');
        Plan::where('code', 'ECO-2GB')->update(['status' => 'draft', 't5_plan_code' => null]);
        $this->post(route('staff.plans.grid'), ['existing_lines' => 'next_renewal', 'reason' => 'turn both on', 'rows' => [
            'ECO-2GB' => $this->row('ECO-2GB', ['status' => 'active', 'name' => 'Renamed 2GB']),   // not ready to sell: nothing of this row saved
            'ECO-5GB' => $this->row('ECO-5GB', ['name' => 'Renamed 5GB']),
        ]])->assertSessionHasErrors('grid');
        $this->assertSame(['draft', '$15 Unlimited Talk & Text + 2GB'], [Plan::where('code', 'ECO-2GB')->value('status'), Plan::where('code', 'ECO-2GB')->value('name')]);
        $this->assertSame('Renamed 5GB', Plan::where('code', 'ECO-5GB')->value('name'));
    }

    public function test_only_admin_opens_the_grid(): void
    {
        $this->staff('csr');
        $this->get(route('staff.plans.grid'))->assertForbidden();
    }

    public function test_minutes_sms_unlimited_data_with_high_speed_family_and_network(): void
    {
        $this->staff('admin');
        $this->get(route('staff.plans.grid', ['kind' => 'plan']))->assertOk()->assertSee('PWG 511')->assertSee('(via Telgoo5)')
            ->assertSee('name="rows[ECO-5GB][unlimited_talk]"', false)->assertSee('name="rows[ECO-5GB][account_type]"', false);

        $this->post(route('staff.plans.grid'), ['existing_lines' => 'next_renewal', 'reason' => 'classify plans', 'rows' => [
            'ECO-20GB' => $this->row('ECO-20GB', ['unlimited_data' => '1', 'high_speed_mb' => '20480', 'account_type' => 'family']),
            'ECO-NODATA' => $this->row('ECO-NODATA', ['unlimited_talk' => '0', 'talk_minutes' => '500', 'unlimited_text' => '0', 'texts' => '1000', 'network' => 'att']),
        ]])->assertSessionHas('ok');

        $u = Plan::where('code', 'ECO-20GB')->sole();
        $this->assertSame([true, 20480, 'family'], [$u->unlimited_data, $u->high_speed_mb, $u->account_type]);
        $this->assertStringContainsString('unlimited data (20 GB high speed)', \App\Support\Fmt::allowance($u));
        $n = Plan::where('code', 'ECO-NODATA')->sole();
        $this->assertSame([false, 500, false, 1000, ['att']], [$n->unlimited_talk, $n->talk_minutes, $n->unlimited_text, $n->texts, $n->networks]);
    }
}

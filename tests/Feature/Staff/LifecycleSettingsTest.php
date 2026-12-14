<?php

namespace Tests\Feature\Staff;

use App\Support\Settings;
use App\Support\SettingsRegistry;

class LifecycleSettingsTest extends StaffTestCase
{
    private function form(array $over = []): array
    {
        $f = [];
        foreach (SettingsRegistry::group('plans') as $k => $d) {
            $f[str_replace('.', '__', $k)] = $d[2] === 'money' ? number_format($d[3] / 100, 2) : $d[3];
        }

        return array_merge($f, ['reason' => 'owner decision'], $over);
    }

    public function test_the_page_follows_the_lifecycle_and_the_fee_is_in_dollars(): void
    {
        $this->staff('admin');
        $this->assertSame(['plans.tax_display', 'plans.grace_days', 'plans.number_retention_days', 'plans.reactivation_fee_cents', 'plans.autopay_hours_before',
            'plans.postpaid.tax_display', 'plans.postpaid.grace_days', 'plans.postpaid.suspended_days', 'plans.postpaid.number_retention_days', 'plans.postpaid.reactivation_fee_cents'],
            array_keys(SettingsRegistry::group('plans')));

        $this->get('/settings/plans')->assertOk()->assertSee('Prepaid plans')->assertSee('Postpaid plans')->assertSee('Bill due')->assertSee('line keeps working')->assertSee('30 days suspended')
            ->assertSee('5 days grace')->assertSee('30 days to reactivate')->assertSee('Number released')
            ->assertDontSee('Line during grace')->assertDontSee('Deactivate after suspended')->assertDontSee('Renewal reminder');

        $this->post('/settings/plans', $this->form(['plans__reactivation_fee_cents' => '$5.00', 'plans__grace_days' => '3']))->assertRedirect();
        $this->assertSame([500, 3], [Settings::get('plans.reactivation_fee_cents'), Settings::get('plans.grace_days')]);
        $this->get('/settings/plans')->assertSee('value="5.00"', false)->assertSee('3 days grace')->assertSee('fee $5.00');

        $this->post('/settings/plans', $this->form(['plans__reactivation_fee_cents' => '5 dollars']))->assertSessionHasErrors('plans__reactivation_fee_cents');
        $this->post('/settings/plans', $this->form(['plans__reactivation_fee_cents' => '2000.00']))->assertSessionHasErrors('plans__reactivation_fee_cents');
    }
}

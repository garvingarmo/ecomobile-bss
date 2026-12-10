<?php

namespace Tests\Feature\Plans;

use App\Models\Plan;
use App\Models\ServiceZip;
use App\Models\TaxRule;
use App\Support\Settings;

class PlanPagesTest extends PlanTestCase
{
    private function form(array $over = []): array
    {
        return array_merge([
            'code' => 'eco-15', 'internal_name' => '$15 plan', 'name' => '$15 Plan', 'plan_type' => 'talk_text_data',
            'service_type' => 'prepaid', 'account_type' => 'single', 'group' => 'regular', 'display_order' => 20,
            'max_lines' => 1, 'networks' => ['tmo'], 'data_mb' => 10240, 'cycle_type' => 'days', 'cycle_days' => 30,
            'states_mode' => 'some', 'states' => ['FL', 'NY'], 'channels' => ['portal', 'myaccount'], 'esim_allowed' => 1,
            'physical_allowed' => 1, 'unlimited_talk' => 1, 'advance_months_max' => 3, 'advance_discount_pct' => 5,
            'autopay_discount_card' => '1.00', 'reason' => 'new plan',
        ], $over);
    }

    public function test_admin_creates_edits_prices_maps_and_activates_a_plan(): void
    {
        $this->staff('admin');
        $this->get('/plans/new')->assertOk()->assertSee('New plan');

        $this->post('/plans', $this->form())->assertRedirect('/plans/ECO-15');
        $plan = Plan::where('code', 'ECO-15')->sole();
        $this->assertSame(['FL', 'NY'], $plan->states);
        $this->assertSame(100, $plan->autopay_discount_card_cents);
        $this->assertTrue($plan->unlimited_talk);
        $this->get('/plans/ECO-15')->assertOk()->assertSee('Not ready to sell');

        $this->post('/plans/ECO-15', array_diff_key($this->form(['name' => '$15 Unlimited', 'reason' => 'better name']), ['code' => 1]))
            ->assertRedirect('/plans/ECO-15');
        $this->assertSame('$15 Unlimited', $plan->fresh()->name);

        $this->post('/plans/ECO-15/price', ['price' => '15.00', 'activation_fee' => '5', 'existing_lines' => 'next_renewal', 'reason' => 'launch price'])->assertRedirect();
        $cp = $this->carrierPlan();
        $this->post('/plans/ECO-15/mappings', ['carrier_plan_id' => $cp->id, 'features' => 'WFC, VM', 'esim_route' => 1, 'publish_status' => 'manual', 'reason' => 'on PWG'])->assertRedirect();
        $this->post('/plans/ECO-15/status', ['status' => 'active', 'reason' => 'go live'])->assertRedirect();
        $this->assertSame('active', $plan->fresh()->status);

        $this->get('/plans/ECO-15')->assertSee('$15.00')->assertSee('WFC, VM')->assertSee('better name')->assertDontSee('Not ready to sell');
        $this->get('/plans')->assertOk()->assertSee('$15 Unlimited');
    }

    public function test_activating_an_incomplete_plan_is_refused_with_the_reasons(): void
    {
        $this->staff('admin');
        $this->post('/plans', $this->form());
        $this->post('/plans/ECO-15/status', ['status' => 'active', 'reason' => 'go live'])->assertSessionHasErrors('status');
        $this->assertSame('draft', Plan::where('code', 'ECO-15')->value('status'));
    }

    public function test_csr_can_view_but_not_change(): void
    {
        $this->sellable();
        $this->staff('csr');
        $this->get('/plans')->assertOk();
        $this->get('/plans/ECO-10')->assertOk()->assertDontSee('Set a new price');
        $this->get('/plans/new')->assertForbidden();
        $this->post('/plans/ECO-10/price', ['price' => '1', 'existing_lines' => 'immediate', 'reason' => 'sneaky'])->assertForbidden();
    }

    public function test_reason_is_required_and_codes_are_unique(): void
    {
        $this->staff('admin');
        $this->post('/plans', $this->form(['reason' => '']))->assertSessionHasErrors('reason');
        $this->post('/plans', $this->form());
        $this->post('/plans', $this->form())->assertSessionHasErrors('code');
        $this->post('/plans/ECO-15/clone', ['new_code' => 'eco-15b', 'reason' => 'a copy'])->assertRedirect('/plans/ECO-15B');
    }

    public function test_tax_rules_page(): void
    {
        $this->staff('admin');
        $this->post('/tax-rules', ['name' => 'NJ sales tax', 'level' => 'state', 'states' => 'nj', 'kind' => 'rate', 'value' => '6.625', 'charged_on' => 'all', 'reason' => 'fallback'])->assertRedirect();
        $rule = TaxRule::sole();
        $this->assertSame([66250, ['NJ']], [$rule->rate_ppm, $rule->states]);
        $this->get('/tax-rules')->assertSee('6.625 %');

        $this->post("/tax-rules/{$rule->id}/toggle", ['reason' => 'not needed'])->assertRedirect();
        $this->assertFalse($rule->fresh()->active);
        $this->post('/tax-rules', ['name' => 'x', 'level' => 'state', 'states' => 'New York', 'kind' => 'rate', 'value' => '1', 'charged_on' => 'all', 'reason' => 'bad state'])->assertSessionHasErrors('states');
    }

    public function test_service_area_import_and_toggle(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'zips').'.csv';
        file_put_contents($path, "zip,city,state,county\n32225,Jacksonville,FL,Duval\n1001,Agawam,MA,Hampden\nabc,X,FL,\n");

        $this->artisan('zips:import', ['file' => $path])->expectsOutputToContain('DRY RUN')->assertSuccessful();
        $this->assertSame(0, ServiceZip::count());
        $this->artisan('zips:import', ['file' => $path, '--apply' => true])->assertSuccessful();
        $this->assertSame(['01001', '32225'], ServiceZip::orderBy('zip')->pluck('zip')->all());

        $this->staff('admin');
        $this->get('/service-area?q=322')->assertOk()->assertSee('Jacksonville');
        $this->post('/service-area/32225/toggle', ['reason' => 'storm area'])->assertRedirect();
        $this->assertFalse(ServiceZip::find('32225')->active);
    }

    /** The footprint file is uploaded on the page (owner, Dec 10 2026: not through a file manager), checked, then saved. */
    public function test_service_area_upload_previews_then_saves(): void
    {
        ServiceZip::create(['zip' => '99501', 'state' => 'AK', 'active' => true]);
        $this->staff('admin');
        $csv = "Zip Code\tCity\tState\n32225\tJacksonville\tFL\n1001\tAgawam\tMA\n98101-1234\tSeattle\tWA\nnope\tX\tFL\n";
        $file = \Illuminate\Http\UploadedFile::fake()->createWithContent('pwg-footprint.csv', $csv);

        $r = $this->post(route('staff.service-area.upload'), ['file' => $file, 'off_missing' => 1])->assertRedirect();
        $this->assertSame(1, ServiceZip::count());   // nothing saved yet
        $this->get($r->headers->get('Location'))->assertOk()->assertSee('Check before saving')->assertSee('pwg-footprint.csv')
            ->assertSee('1 switched off')->assertSee('3: FL 1, MA 1, WA 1');
        parse_str((string) parse_url($r->headers->get('Location'), PHP_URL_QUERY), $q);

        $this->post(route('staff.service-area.apply'), ['upload' => $q['upload'], 'off_missing' => 1, 'reason' => 'PWG footprint'])
            ->assertSessionHas('ok', 'Service area saved: 3 new ZIPs, 0 updated, 1 not in the file switched off (1 rows were not a ZIP and state).');
        $this->assertSame(['01001', '32225', '98101'], ServiceZip::where('active', true)->orderBy('zip')->pluck('zip')->all());
        $this->assertFalse(ServiceZip::find('99501')->active);
        $this->post(route('staff.service-area.apply'), ['upload' => $q['upload'], 'reason' => 'again'])->assertSessionHasErrors('file');   // used once

        $this->staff('csr');
        $this->post(route('staff.service-area.upload'), ['file' => \Illuminate\Http\UploadedFile::fake()->createWithContent('x.csv', $csv)])->assertForbidden();
    }

    /** PWG sends the footprint as Excel (ZIP, State_Abbrv, coverage columns): read from its first sheet. */
    public function test_service_area_reads_pwgs_excel_footprint(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'fp').'.xlsx';
        $z = new \ZipArchive;
        $z->open($path, \ZipArchive::CREATE);
        $z->addFromString('xl/workbook.xml', '<workbook xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Activation Footprint" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $z->addFromString('xl/_rels/workbook.xml.rels', '<Relationships><Relationship Id="rId1" Type="worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
        $z->addFromString('xl/sharedStrings.xml', '<sst><si><t>ZIP</t></si><si><t>State_Abbrv</t></si><si><t>Pops</t></si><si><t>03102</t></si><si><t>NH</t></si></sst>');
        $z->addFromString('xl/worksheets/sheet1.xml', '<worksheet><sheetData>'
            .'<row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>1</v></c><c r="C1" t="s"><v>2</v></c></row>'
            .'<row r="2"><c r="A2" t="s"><v>3</v></c><c r="B2" t="s"><v>4</v></c><c r="C2"><v>33914</v></c></row>'
            .'<row r="3"><c r="A3"><v>1001</v></c><c r="B3" t="inlineStr"><is><t>MA</t></is></c></row>'
            .'</sheetData></worksheet>');
        $z->close();

        $this->artisan('zips:import', ['file' => $path, '--apply' => true])->expectsOutputToContain('States: MA 1, NH 1')->assertSuccessful();
        $this->assertSame(['01001', '03102'], ServiceZip::where('active', true)->orderBy('zip')->pluck('zip')->all());

        $this->staff('admin');
        $file = new \Illuminate\Http\UploadedFile($path, 'Activation_Footprint_November_2026.xlsx', null, null, true);
        $this->post(route('staff.service-area.upload'), ['file' => $file])->assertRedirect()->assertSessionHasNoErrors();
        @unlink($path);
    }

    public function test_plan_settings_group_with_choices(): void
    {
        $this->staff('admin');
        $this->get('/settings/plans')->assertOk()->assertSee('Prices are shown')->assertSee('Tax included');
        $fields = [];
        foreach (\App\Support\SettingsRegistry::group('plans') as $k => $d) {
            $fields[str_replace('.', '__', $k)] = $d[3];
        }
        $this->post('/settings/plans', ['plans__tax_display' => 'included', 'reason' => 'owner decision'] + $fields)->assertRedirect();
        $this->assertSame('included', Settings::get('plans.tax_display'));
        $this->post('/settings/plans', ['plans__tax_display' => 'nonsense', 'reason' => 'bad value'] + $fields)->assertSessionHasErrors('plans__tax_display');
    }
}

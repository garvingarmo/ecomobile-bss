<?php

namespace Tests\Feature\Telgoo5;

use App\Models\Customer;
use App\Models\Line;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** telgoo5:load-customers: Telgoo5's customer download (several CSV files) into the BSS, flagged as run by Telgoo5. */
class Telgoo5LoadCustomersTest extends \Tests\Feature\Staff\StaffTestCase
{

    /** The download's columns as the owner sent them (Dec 9 2026): repeated names, SSN included. */
    private const HEADER = ['#', 'Account Type', 'Enrollment ID', 'Account Number', 'Address 1', 'Address 2', 'Advertising Code', 'Billing Address 1', 'Billing Address 2',
        'Billing City', 'Billing State', 'Billing Zipcode', 'Certification Program', 'City', 'State', 'ZIP', 'Company ID', 'Contact Phone', 'Customer ID',
        'Subscriber Status', 'Application Activation Date', 'Date of Birth', 'Email Address', 'Fax Number', 'Prefix', 'First Name', 'Middle Name', 'Last Name',
        'Main MDN', 'Referred By', 'SSN', 'SIM', 'Created By', 'Lifeline Activation Date', 'Disconnection Date', 'Disconnected By', 'Reconnection Date',
        'Reconnected By', 'Suspension Date', 'Suspended By', 'Billing Address1', 'Billing Address2', 'Billing City', 'Billing State', 'Billing Zip Code',
        'Activation Date', 'Date Created', 'Disconnect Date', 'Date Until Disconnected', 'Date Until Suspended', 'First Name', 'Last Name', 'Address 1',
        'Address 2', 'City', 'State', 'Zip', 'Cellular Phone', 'Contact Phone', 'Email', 'Current Plan Name', 'Carrier'];

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('carriers:setup', ['--apply' => true]);
        $this->artisan('billing-codes:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-billing-codes.json'), '--apply' => true]);
        $this->artisan('carrier-plans:load', ['carrier' => 'pwg', 'file' => base_path('database/data/pwg-plans.json'), '--apply' => true]);
        $this->artisan('plans:load', ['file' => base_path('database/data/ecomobile-plans.json'), '--apply' => true]);
        $this->dir = sys_get_temp_dir().'/t5load-'.uniqid();
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.'/*') ?: []);
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function row(array $v): array
    {
        $out = array_fill(0, count(self::HEADER), '');
        foreach ($v as $col => $val) {
            $out[array_search($col, self::HEADER, true)] = $val;
        }

        return $out;
    }

    private function write(string $name, array $rows, string $delim = ','): void
    {
        $h = fopen($this->dir.'/'.$name, 'w');
        fwrite($h, "\xEF\xBB\xBF");
        fputcsv($h, self::HEADER, $delim);
        foreach ($rows as $r) {
            fputcsv($h, $this->row($r), $delim);
        }
        fclose($h);
    }

    public function test_dry_run_then_load_current_past_and_family_without_the_ssn(): void
    {
        $this->write('active.csv', [
            ['Enrollment ID' => 'A100', 'Account Number' => '5100', 'Customer ID' => '900', 'Subscriber Status' => 'Active', 'First Name' => 'MARIA', 'Last Name' => 'LOPEZ',
                'SSN' => '123-45-6789', 'Cellular Phone' => '6195550100', 'Main MDN' => '6195550100', 'Address 1' => '1 Main St', 'City' => 'San Diego', 'State' => 'CA',
                'ZIP' => '92101', 'Date of Birth' => '03/04/1988', 'Email Address' => 'maria@example.test', 'SIM' => '8901260000000001000',
                'Activation Date' => '01-05-2025', 'Current Plan Name' => 'EcoMobile 5GB', 'Carrier' => 'Tmobile PWG',
                'Disconnection Date' => '06/01/2024'],   // reconnected since: Active wins over the old date
            // a family member listed before its main line
            ['Enrollment ID' => 'A101', 'Subscriber Status' => 'Active', 'First Name' => 'LUIS', 'Last Name' => 'LOPEZ', 'Cellular Phone' => '6195550101',
                'Main MDN' => '6195550100', 'Carrier' => 'TMB', 'Customer ID' => '901'],
        ]);
        // a second file: the same line with more data, a past customer, and a row with no key
        $this->write('more.tsv.csv', [
            ['Enrollment ID' => 'A100', 'Billing Address1' => 'PO Box 9', 'Billing City' => 'San Diego', 'Billing State' => 'CA', 'Billing Zip Code' => '92102', 'Email' => 'other@example.test'],
            ['Enrollment ID' => 'A200', 'Subscriber Status' => 'Inactive', 'First Name' => 'OLD', 'Last Name' => 'CUSTOMER', 'Cellular Phone' => '6195550200',
                'Disconnection Date' => '2026-02-01', 'Carrier' => 'BLUECONNECTSATT', 'Customer ID' => '902'],
            ['First Name' => 'NOKEY'],
        ], "\t");

        $this->artisan('telgoo5:load-customers', ['dir' => $this->dir])->expectsOutputToContain('DRY RUN')
            ->expectsOutputToContain('Lines found: 3 (1 rows without')->expectsOutputToContain('Account Number: 1 different; shared by several lines: 0')->expectsOutputToContain('New lines would be loaded: 3')->assertSuccessful();
        $this->assertSame(0, Line::count());

        $this->artisan('telgoo5:load-customers', ['dir' => $this->dir, '--apply' => true])->expectsOutputToContain('New lines loaded: 3')->assertSuccessful();
        $maria = Line::where('msisdn', '6195550100')->sole();
        $this->assertSame('active', $maria->status);
        $this->assertNull($maria->t5_checked_at);   // loaded from the file, not yet checked with Telgoo5
        $c = $maria->customer;
        $this->assertSame(['telgoo5', 'Maria', 'maria@example.test', '1988-03-04', '2025-01-05', 'A100', '5100', 'EcoMobile 5GB', 'PO Box 9'],
            [$c->managed_by, $c->first_name, $c->email, $c->dob->toDateString(), $maria->activated_at->toDateString(), $maria->t5_enrollment_id,
                $c->t5_account_number, $maria->t5_data['plan_name'], $c->addresses()->where('kind', 'mailing')->value('address1')]);
        $this->assertSame($c->id, Line::where('msisdn', '6195550101')->value('customer_id'));   // the family member joined its main line's account
        $old = Line::where('t5_enrollment_id', 'A200')->sole();
        $this->assertSame(['deactivated', 'closed', 'bc', null, '6195550200'], [$old->status, $old->customer->status, $old->carrier->code, $old->msisdn, $old->t5_data['former_mdn']]);
        $this->assertSame(2, Customer::count());
        // the SSN is never kept anywhere
        $this->assertStringNotContainsString('123-45-6789', json_encode([Customer::all()->makeVisible(['pin'])->toArray(), Line::all()->toArray()]));

        // run again: nothing new, existing lines left alone
        $this->artisan('telgoo5:load-customers', ['dir' => $this->dir, '--apply' => true])->expectsOutputToContain('New lines loaded: 0. Already in the BSS: 3')->assertSuccessful();
    }

    /** Telgoo5's other download shapes: UTF-16 tab text with a stray quote mark, and old Mac line ends; lists compared. */
    public function test_unicode_tab_files_stray_quotes_and_mac_line_ends_are_read_and_compared(): void
    {
        $line = fn (array $v) => implode("\t", $this->row($v));
        $tsv = implode("\r\n", [implode("\t", self::HEADER),
            $line(['Enrollment ID' => 'A300', 'Subscriber Status' => 'Active', 'First Name' => 'ANA', 'Last Name' => 'DIAZ', 'Cellular Phone' => '6195550300',
                'Address 1' => '12 "B" St Apt 5\'6"', 'City' => 'Chula Vista', 'State' => 'CA', 'ZIP' => '91910', 'Carrier' => 'TMB']),
            $line(['Enrollment ID' => 'A301', 'Subscriber Status' => 'Suspend', 'First Name' => 'BEN', 'Last Name' => 'DIAZ', 'Cellular Phone' => '6195550301', 'Carrier' => 'TMB']),
        ])."\r\n";
        file_put_contents($this->dir.'/unicode.csv', "\xFF\xFE".mb_convert_encoding($tsv, 'UTF-16LE', 'UTF-8'));
        touch($this->dir.'/unicode.csv', time() - 3600);
        // a newer list, comma separated with old Mac line ends: A300 again with a different status, plus one more line
        $csv = implode("\r", [implode(',', self::HEADER), implode(',', $this->row(['Enrollment ID' => 'A300', 'Subscriber Status' => 'Suspend', 'Cellular Phone' => '6195550300'])),
            implode(',', $this->row(['Enrollment ID' => 'A302', 'Subscriber Status' => 'Active', 'Cellular Phone' => '6195550302', 'Carrier' => 'TMB']))]);
        file_put_contents($this->dir.'/newer.csv', $csv);

        $this->artisan('telgoo5:load-customers', ['dir' => $this->dir])
            ->expectsOutputToContain('read as: UTF-16, tab separated, Windows line ends, '.count(self::HEADER).' columns')
            ->expectsOutputToContain('read as: UTF-8, comma separated, old Mac line ends')
            ->expectsOutputToContain('never read: SSN')
            ->expectsOutputToContain('Lines found: 3.')
            ->expectsOutputToContain('In how many lists each line appears: 1 list: 2, 2 lists: 1.')
            ->expectsOutputToContain('Lines whose lists disagree, by field (the newest list wins): status 1.')
            ->assertSuccessful();
        $this->artisan('telgoo5:load-customers', ['dir' => $this->dir, '--apply' => true])->assertSuccessful();
        $ana = Line::where('msisdn', '6195550300')->sole();
        $this->assertSame(['suspended', 'Ana', '12 "B" St Apt 5\'6'], [$ana->status, $ana->customer->first_name, $ana->customer->address1]);
    }

    /** Telgoo5 reuses numbers: the line in service holds it, past lines keep it as their former number; both found by search. */
    public function test_a_reused_number_stays_with_the_line_in_service(): void
    {
        $this->write('list.csv', [
            ['Enrollment ID' => 'A400', 'Subscriber Status' => 'Inactive', 'First Name' => 'PAST', 'Last Name' => 'OWNER', 'Cellular Phone' => '6195550400',
                'Main MDN' => '6195550400', 'Disconnection Date' => '01/02/2024', 'Customer ID' => '940'],
            ['Enrollment ID' => 'A401', 'Subscriber Status' => 'Active', 'First Name' => 'NEW', 'Last Name' => 'OWNER', 'Cellular Phone' => '6195550400',
                'Main MDN' => '6195550400', 'Customer ID' => '941', 'Carrier' => 'TMB'],
            ['Enrollment ID' => 'A402', 'Subscriber Status' => 'Inactive', 'First Name' => 'OTHER', 'Last Name' => 'PAST', 'Cellular Phone' => '6195550402', 'Customer ID' => '942'],
        ]);
        $this->artisan('telgoo5:load-customers', ['dir' => $this->dir])
            ->expectsOutputToContain('Subscriber status as written: Inactive 2, Active 1.')
            ->expectsOutputToContain('Main MDN: same as the line 2, another number (family) 0, empty 1.')
            ->expectsOutputToContain('numbers on more than one line 1')
            ->assertSuccessful();
        $this->artisan('telgoo5:load-customers', ['dir' => $this->dir, '--apply' => true])->expectsOutputToContain('New lines loaded: 3')->assertSuccessful();
        $past = Line::where('t5_enrollment_id', 'A400')->sole();
        $now = Line::where('t5_enrollment_id', 'A401')->sole();
        $this->assertSame([null, '6195550400', '6195550400'], [$past->msisdn, $past->t5_data['former_mdn'], $now->msisdn]);
        $this->assertSame('(619) 555-0400 (former)', $past->numberLabel());
        $this->assertNotSame($past->customer_id, $now->customer_id);

        $this->staff('csr');
        $this->get(route('staff.customers', ['q' => '6195550400']))->assertRedirect(route('staff.customers.show', ['customer' => $now->customer_id, 'tab' => 'lines', 'line' => $now->id]));
        $this->get(route('staff.customers', ['q' => '6195550402']))->assertRedirect(route('staff.customers.show', Line::where('t5_enrollment_id', 'A402')->value('customer_id')));
    }

    /** Examples without personal details; the owner's known families joined onto one account. */
    public function test_examples_hide_personal_details_and_families_are_joined(): void
    {
        $this->write('list.csv', [
            ['Enrollment ID' => 'A500', 'Subscriber Status' => 'Inactive', 'First Name' => 'SECRETNAME', 'Address 1' => '77 Hidden Rd', 'Customer ID' => '950',
                'Date Created' => '02/03/2023', 'SIM' => '8901260000000005500', 'Current Plan Name' => 'EcoMobile 5GB'],
            ['Enrollment ID' => 'A501', 'Subscriber Status' => 'Active', 'First Name' => 'MAIN', 'Last Name' => 'FAM', 'Cellular Phone' => '6195550501', 'Customer ID' => '951', 'Carrier' => 'TMB'],
            ['Enrollment ID' => 'A502', 'Subscriber Status' => 'Active', 'First Name' => 'KID', 'Last Name' => 'FAM', 'Cellular Phone' => '6195550502', 'Customer ID' => '952', 'Carrier' => 'TMB'],
        ]);
        $this->artisan('telgoo5:load-customers', ['dir' => $this->dir, '--examples' => 'no-number'])
            ->expectsOutputToContain('Examples of no-number: 1 lines')->doesntExpectOutputToContain('SECRETNAME')->doesntExpectOutputToContain('Hidden')->assertSuccessful();
        $this->assertSame(0, Line::count());

        $this->artisan('telgoo5:load-customers', ['dir' => $this->dir, '--apply' => true])->assertSuccessful();
        $main = Line::where('msisdn', '6195550501')->sole();
        $kid = Line::where('msisdn', '6195550502')->sole();
        $kidAccount = $kid->customer;
        $this->artisan('accounts:join-lines', ['main' => '6195550501', 'members' => ['6195550502']])->expectsOutputToContain('DRY RUN')->assertSuccessful();
        $this->assertSame($kidAccount->id, $kid->fresh()->customer_id);
        $this->artisan('accounts:join-lines', ['main' => '6195550501', 'members' => ['6195550502'], '--apply' => true])->expectsOutputToContain('now has 2 lines')->assertSuccessful();
        $this->assertSame([$main->customer_id, 'closed'], [$kid->fresh()->customer_id, $kidAccount->fresh()->status]);
        // a later refresh from Telgoo5 keeps the line on its family account
        app(\App\Telgoo5\Mirror::class)->sync(['enrollment_id' => 'A502', 'customer_id' => '952', 'mdn' => '6195550502', 'status' => 'Active', 'carrier' => 'TMB']);
        $this->assertSame($main->customer_id, $kid->fresh()->customer_id);
    }

    /** Never-activated applications can be left out; lines sharing a Telgoo5 Account Number can go on one account. */
    public function test_never_activated_left_out_and_families_grouped_by_account_number(): void
    {
        $this->write('list.csv', [
            ['Enrollment ID' => 'AECN5', 'Subscriber Status' => 'Inactive', 'First Name' => 'NEVER', 'Customer ID' => '960', 'Application Activation Date' => '2015-11-04 10:45:06'],
            ['Enrollment ID' => 'A601', 'Account Number' => '77001', 'Subscriber Status' => 'Active', 'First Name' => 'HOLDER', 'Last Name' => 'FAM',
                'Cellular Phone' => '6195550601', 'Customer ID' => '961', 'Carrier' => 'TMB'],
            ['Enrollment ID' => 'A602', 'Account Number' => '77001', 'Subscriber Status' => 'Active', 'First Name' => 'KID', 'Last Name' => 'FAM',
                'Cellular Phone' => '6195550602', 'Customer ID' => '962', 'Carrier' => 'TMB'],
        ]);
        $this->artisan('telgoo5:load-customers', ['dir' => $this->dir, '--examples' => 'shared-account'])
            ->expectsOutputToContain('Telgoo5 Account Numbers shared by several lines: 1')->assertSuccessful();
        $this->artisan('telgoo5:load-customers', ['dir' => $this->dir, '--skip-never-activated' => true, '--group-by-account' => true, '--apply' => true])
            ->expectsOutputToContain('Left out (never activated: no number, no SIM, not in service): 1.')->expectsOutputToContain('New lines loaded: 2')->assertSuccessful();
        $this->assertSame(0, Line::where('t5_enrollment_id', 'AECN5')->count());
        $holder = Line::where('msisdn', '6195550601')->sole()->customer;
        $this->assertSame([$holder->id, 'Holder', 1], [Line::where('msisdn', '6195550602')->value('customer_id'), $holder->fresh()->first_name, Customer::count()]);
        // the member's refresh from Telgoo5 does not rename the account
        app(\App\Telgoo5\Mirror::class)->sync(['enrollment_id' => 'A602', 'customer_id' => '962', 'account_no' => '77001', 'mdn' => '6195550602', 'status' => 'Active', 'first_name' => 'KID']);
        $this->assertSame('Holder', $holder->fresh()->first_name);
    }

    /** Telgoo5 answers a member's line with the main holder's name: the member's own holder comes from the files and stays. */
    public function test_holders_from_the_files_and_a_refresh_keeps_a_members_own_holder(): void
    {
        $mirror = app(\App\Telgoo5\Mirror::class);
        $plan = (string) \App\Models\Plan::where('kind', 'plan')->value('t5_plan_code');
        $base = ['status' => 'Active', 'carrier' => 'TMB', 'plan_code' => $plan, 'last_name' => 'TIERNAN'];
        $mirror->sync($base + ['enrollment_id' => 'M1', 'customer_id' => '1', 'mdn' => '2066604952', 'first_name' => 'MARK', 'child_info' => ['K1' => ['mdn' => '2068186390']]]);
        $kid = $mirror->sync($base + ['enrollment_id' => 'K1', 'customer_id' => '2', 'mdn' => '2068186390', 'first_name' => 'MARK',
            'parent_info' => ['telephone_number' => '2066604952']]);   // Telgoo5's answer: the main holder's name
        $this->assertSame('Mark Tiernan', $kid->fresh()->holder()['name']);

        $this->write('people.csv', [
            ['Enrollment ID' => 'K1', 'First Name' => 'SHARON', 'Last Name' => 'TIERNAN', 'Account Number' => '7002', 'Cellular Phone' => '2068186390', 'Main MDN' => '2066604952'],
            ['Enrollment ID' => 'M1', 'First Name' => 'MARK', 'Last Name' => 'TIERNAN', 'Account Number' => '7001', 'Cellular Phone' => '2066604952', 'Main MDN' => '2066604952'],
            ['Enrollment ID' => 'X9', 'First Name' => 'NOT', 'Last Name' => 'HERE', 'Cellular Phone' => '6195559999'],
        ]);
        $this->artisan('telgoo5:load-customers', ['dir' => $this->dir, '--holders' => true])
            ->expectsOutputToContain('Line holders would be written: 2 (of them on family member lines: 1)')->expectsOutputToContain('Not in the BSS: 1')->assertSuccessful();
        $this->assertSame('Mark Tiernan', $kid->fresh()->holder()['name']);
        $this->artisan('telgoo5:load-customers', ['dir' => $this->dir, '--holders' => true, '--apply' => true])->assertSuccessful();
        $this->assertSame(['Sharon Tiernan', '7002', 'download'], [$kid->fresh()->holder()['name'], $kid->fresh()->holder()['account_no'], $kid->fresh()->holder()['source']]);
        $this->assertSame(2, Line::count());   // nothing else loaded

        // Telgoo5 refreshes the member line with Mark's name again: Sharon stays; the main line takes Telgoo5's answer
        $mirror->sync($base + ['enrollment_id' => 'K1', 'customer_id' => '2', 'mdn' => '2068186390', 'first_name' => 'MARK',
            'parent_info' => ['telephone_number' => '2066604952']]);
        $this->assertSame('Sharon Tiernan', $kid->fresh()->holder()['name']);
        $mirror->sync($base + ['enrollment_id' => 'M1', 'customer_id' => '1', 'mdn' => '2066604952', 'first_name' => 'MARKUS', 'child_info' => ['K1' => ['mdn' => '2068186390']]]);
        $this->assertSame('Markus Tiernan', Line::where('t5_enrollment_id', 'M1')->sole()->holder()['name']);
    }
}

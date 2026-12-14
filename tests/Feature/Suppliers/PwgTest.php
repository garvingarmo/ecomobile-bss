<?php

namespace Tests\Feature\Suppliers;

use App\Models\SupplierCall;
use App\Suppliers\NotConfirmedYet;
use App\Suppliers\Outcome;
use App\Suppliers\Pwg\Client;
use App\Suppliers\Pwg\PwgSupplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Answers below are PWG's own samples from its API document (10/23/2023). */
class PwgTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://pwg.test/api/';

    private const QUERY_SIM_OK = <<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<wholeSaleApi xmlns="http://www.oss.vcarecorporation.com/oss" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">
<session><clec><id>1004</id></clec><timestamp>20210105075106</timestamp></session>
<response status='success' timestamp='20210105075106' type='GetQuerySIMResponse'>
<SIM>8901260000000001236</SIM>
<ACTIVATIONELIGIBLE>FALSE</ACTIVATIONELIGIBLE>
<WFCEligible>TRUE</WFCEligible>
<PUK1>04742099</PUK1>
<PUK2>00930130</PUK2>
<CREATEDATE>2017-04-11T09:40:20Z</CREATEDATE>
<EXPIRATIONDATE></EXPIRATIONDATE>
<ICCIDSTATUS>INUSE</ICCIDSTATUS>
<statusCode>SUCCESS</statusCode>
<description>SUCCESS</description>
</response>
</wholeSaleApi>
XML;

    private const FAILURE = <<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<wholeSaleApi xmlns="http://www.oss.vcarecorporation.com/oss" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">
<session><clec><id>1004</id></clec><timestamp>20200603093324</timestamp></session>
<response timestamp="20200603093324" status="failure">
<errors><error><code>GENS-0031</code><message>SIM NOT FOUND</message></error></errors>
</response>
</wholeSaleApi>
XML;

    private const SERVICE_INFO = <<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<wholeSaleApi xmlns="http://www.oss.vcarecorporation.com/oss" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">
<session><clec><id>1004</id></clec><timestamp>20150609122321</timestamp></session>
<response status="success" timestamp="20150609122321" type="GetServiceInfoResponse">
<mdn>9045550101</mdn>
<sim>8901260000000001236</sim>
<IMEI></IMEI>
<status>ACTIVE</status>
<billCycleDay>16</billCycleDay>
<plan><plan>Prepaid Services</plan><effectiveDate>2014-12-15</effectiveDate></plan>
<socs><soc>VM</soc><effectiveDate>2014-12-15</effectiveDate></socs>
<socs><soc>NOROAM</soc><effectiveDate>2015-05-13</effectiveDate></socs>
<BALANCEDETAIL>
<SUBSCRIBERSTATE>RESTRICTED</SUBSCRIBERSTATE>
<HOTLINENUMBER></HOTLINENUMBER>
<HOTLINECHARGEABLE></HOTLINECHARGEABLE>
<PURCHASE><PURCHASEID>128927</PURCHASEID><TARIFFNAME>Activation Plan 2</TARIFFNAME><PLANCODE>1910</PLANCODE>
<BALANCES><SUBSCRIPTIONID>128927</SUBSCRIPTIONID><UOM>SECOND</UOM><BALANCE>60</BALANCE><VALIDFROM>2015-05-13 23:55:08</VALIDFROM><VALIDTO>2015-06-12 23:55:08</VALIDTO></BALANCES>
</PURCHASE>
<PURCHASE><PURCHASEID>128928</PURCHASEID><TARIFFNAME>100 Voice Add on</TARIFFNAME><PLANCODE>1912</PLANCODE>
<BALANCES><SUBSCRIPTIONID>128928</SUBSCRIPTIONID><UOM>SECOND</UOM><BALANCE>6000</BALANCE><VALIDFROM>2015-05-13 23:55:08</VALIDFROM><VALIDTO>2015-06-01 23:55:08</VALIDTO></BALANCES>
</PURCHASE>
<TOTALBALANCE><TALK>101</TALK><TEXT>0</TEXT><DATA>0</DATA></TOTALBALANCE>
</BALANCEDETAIL>
<statusCode>SUCCESS</statusCode>
<description>Successful Subscriber Inquiry</description>
</response>
</wholeSaleApi>
XML;

    private function config(array $override = []): array
    {
        return $override + [
            'base_url' => self::URL, 'clec_id' => '1004', 'username' => 'test-user',
            'token' => 'test-token-not-real', 'pin' => '9999', 'query_retries' => 1,
        ];
    }

    private function supplier(array $override = []): PwgSupplier
    {
        return new PwgSupplier(new Client($this->config($override)));
    }

    public function test_query_sim_sends_the_documented_xml_and_returns_plain_data_with_puks(): void
    {
        Http::fake([self::URL => Http::response(self::QUERY_SIM_OK)]);

        $result = $this->supplier()->querySim('8901260000000001236');

        $this->assertSame(Outcome::Success, $result->outcome);
        $this->assertSame([
            'iccid' => '8901260000000001236', 'status' => 'inuse', 'activation_eligible' => false,
            'wifi_calling_eligible' => true, 'created' => '2017-04-11T09:40:20Z', 'expires' => null,
            'puk1' => '04742099', 'puk2' => '00930130',
        ], $result->data);

        Http::assertSent(function (Request $r) {
            $xml = simplexml_load_string($r->body());

            return $r->method() === 'POST'
                && str_contains($r->header('Content-Type')[0], 'text/xml')
                && (string) $xml->session->clec->id === '1004'
                && (string) $xml->session->clec->agentUser->username === 'test-user'
                && (string) $xml->request['type'] === 'QuerySIM'
                && (string) $xml->request->esn === '8901260000000001236';
        });
    }

    public function test_credentials_and_puks_never_reach_the_log(): void
    {
        Http::fake([self::URL => Http::response(self::QUERY_SIM_OK)]);

        $this->supplier()->querySim('8901260000000001236');

        $call = SupplierCall::sole();
        $this->assertSame('pwg', $call->supplier);
        $this->assertSame('QuerySIM', $call->operation);
        $this->assertFalse($call->state_changing);
        $json = json_encode($call->toArray());
        foreach (['test-token-not-real', '9999', '04742099', '00930130'] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
        $this->assertSame('***', $call->response['PUK1']);
        $this->assertSame('***************1236', $call->request['esn']);
        $this->assertSame('***************1236', $call->response['SIM']);
    }

    public function test_the_full_answer_is_kept_encrypted(): void
    {
        Http::fake([self::URL => Http::response(self::QUERY_SIM_OK)]);

        $this->supplier()->querySim('8901260000000001236');

        $call = SupplierCall::sole();
        $this->assertSame('04742099', $call->response_full['PUK1']);
        $this->assertSame('8901260000000001236', $call->response_full['SIM']);
        $this->assertSame('INUSE', $call->response_full['ICCIDSTATUS']);
        $raw = (string) \DB::table('supplier_calls')->value('response_full');
        $this->assertStringNotContainsString('04742099', $raw);
        $this->assertStringNotContainsString('ICCIDSTATUS', $raw);
        $this->assertArrayNotHasKey('response_full', $call->toArray());
    }

    public function test_failure_answer_is_a_refusal_with_code_and_message(): void
    {
        Http::fake([self::URL => Http::response(self::FAILURE)]);

        $result = $this->supplier()->querySim('8901260000000009999');

        $this->assertSame(Outcome::Failed, $result->outcome);
        $this->assertSame('GENS-0031', $result->errorCode);
        $this->assertSame('SIM NOT FOUND', $result->errorMessage);
        $this->assertSame([], $result->data);
    }

    public function test_duplicate_transaction_refusal_is_sent_again_after_a_short_wait(): void
    {
        $dup = str_replace(['GENS-0031', 'SIM NOT FOUND'], ['ERR', 'Transaction ID can not be duplicate..'], self::FAILURE);
        $n = 0;
        Http::fake(function () use (&$n, $dup) {
            return Http::response(++$n <= 2 ? $dup : self::SERVICE_INFO);
        });

        $result = $this->supplier(['query_retries' => 0])->lineInquiry('9045550101');

        $this->assertTrue($result->ok());
        $this->assertSame(3, $n);
        $this->assertCount(2, $this->pwgWaits);
        $this->assertGreaterThanOrEqual(1.0, $this->pwgWaits[0]);
    }

    public function test_duplicate_transaction_resends_stop_after_three(): void
    {
        $dup = str_replace('SIM NOT FOUND', 'Transaction ID can not be duplicate..', self::FAILURE);
        Http::fake([self::URL => Http::response($dup)]);

        $result = $this->supplier(['query_retries' => 0])->querySim('8901260000000001236');

        $this->assertSame(Outcome::Failed, $result->outcome);
        Http::assertSentCount(1 + Client::DUPLICATE_RESENDS);
    }

    public function test_other_refusals_are_not_resent(): void
    {
        Http::fake([self::URL => Http::response(self::FAILURE)]);

        $this->supplier(['query_retries' => 1])->querySim('8901260000000009999');

        Http::assertSentCount(1);
        $this->assertSame([], $this->pwgWaits);
    }

    public function test_line_inquiry_finds_plan_expiry_balances_and_features(): void
    {
        Http::fake([self::URL => Http::response(self::SERVICE_INFO)]);

        $result = $this->supplier()->lineInquiry('9045550101');

        $this->assertTrue($result->ok());
        $this->assertSame('9045550101', $result->get('msisdn'));
        $this->assertSame('8901260000000001236', $result->get('iccid'));
        $this->assertNull($result->get('imei'));
        $this->assertSame('active', $result->get('status'));
        $this->assertSame('1910', $result->get('plan_code'));
        $this->assertSame('Activation Plan 2', $result->get('plan_name'));
        $this->assertSame('2015-06-12 23:55:08', $result->get('plan_valid_to'));
        $this->assertSame(['talk' => '101', 'text' => '0', 'data' => '0'], $result->get('balance'));
        $this->assertSame(['VM', 'NOROAM'], $result->get('features'));
        // Both states, as on PWG's portal: the network's (T-Mobile) and the OCS (billing) one.
        $this->assertSame(['ACTIVE', 'RESTRICTED', null], [$result->get('carrier_status'), $result->get('ocs_status'), $result->get('hotline_number')]);
        $this->assertSame([['name' => 'Activation Plan 2', 'code' => '1910', 'id' => '128927', 'balances' => [['uom' => 'SECOND', 'balance' => '60', 'subscription' => '128927', 'from' => '2015-05-13 23:55:08', 'to' => '2015-06-12 23:55:08']]]],
            array_slice($result->get('purchases'), 0, 1));
        $this->assertSame('1 min', \App\Lines\LiveStatus::amount('SECOND', '60'));
        $this->assertSame('2.00 GB', \App\Lines\LiveStatus::amount('MB', '2048'));
        $this->assertSame('29.30 GB', \App\Lines\LiveStatus::amount('BYTE', '31457280000'));   // PWG's DATA, as on its portal
        $this->assertSame('20,000 texts', \App\Lines\LiveStatus::amount('EVENT', '20000'));
        $this->assertTrue(\App\Lines\LiveStatus::queued(['balances' => [['to' => '0000-00-00 00:00:00']]]));
        $this->assertFalse(\App\Lines\LiveStatus::queued(['balances' => [['to' => '2027-01-13 02:52:14']]]));
        $this->assertSame(['Prepaid Services', null], [$result->get('rate_plan'), $result->get('billing_code')]);
        Http::assertSent(fn (Request $r) => (string) simplexml_load_string($r->body())->request->mdn === '9045550101');
    }

    public function test_warning_on_success_is_kept(): void
    {
        $body = str_replace('<statusCode>SUCCESS</statusCode>', '<warning>Failed To Add WFC</warning><statusCode>SUCCESS</statusCode>', self::QUERY_SIM_OK);
        Http::fake([self::URL => Http::response($body)]);

        $result = $this->supplier()->querySim('8901260000000001236');

        $this->assertSame(Outcome::Warning, $result->outcome);
        $this->assertSame(['Failed To Add WFC'], $result->warnings);
    }

    public function test_unreadable_answer_and_gateway_error_are_unknown_and_queries_retry(): void
    {
        $n = 0;
        Http::fake(function () use (&$n) {
            $n++;

            return $n === 1 ? Http::response('<html>proxy error</html>', 200) : Http::response('', 502);
        });

        $result = $this->supplier(['query_retries' => 1])->querySim('8901260000000001236');

        $this->assertSame(Outcome::Unknown, $result->outcome);
        $this->assertSame(2, $n);
        $this->assertSame(2, SupplierCall::count());
    }

    public function test_timeout_is_unknown(): void
    {
        Http::fake(fn () => throw new ConnectionException('timed out'));

        $this->assertSame('NO_ANSWER', $this->supplier(['query_retries' => 0])->querySim('8901260000000001236')->errorCode);
    }

    public function test_special_characters_are_escaped(): void
    {
        $xml = (new Client($this->config(['username' => 'a&b<c'])))->xml('QuerySIM', ['esn' => '"><x/>']);

        $parsed = simplexml_load_string($xml);
        $this->assertSame('a&b<c', (string) $parsed->session->clec->agentUser->username);
        $this->assertSame('"><x/>', (string) $parsed->request->esn);
    }

    public function test_missing_login_is_refused_before_any_call(): void
    {
        Http::fake();
        $this->expectException(\RuntimeException::class);
        try {
            $this->supplier(['token' => ''])->querySim('8901260000000001236');
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_plan_code_and_hotline_requests_are_sent_as_the_portal_sends_them(): void
    {
        $ok = '<?xml version="1.0"?><wholeSaleApi xmlns="http://www.oss.vcarecorporation.com/oss"><response status="success" type="R"><statusCode>SUCCESS</statusCode></response></wholeSaleApi>';
        Http::fake([self::URL => Http::response($ok)]);
        $pwg = $this->supplier();

        $this->assertTrue($pwg->changePlan('9045550101', '8901260000000001236', '888')->ok());
        $this->assertTrue($pwg->changeBillingCode('9045550101', 'G01POOL500')->ok());
        $this->assertTrue($pwg->purchasePlan('9045550101', '511')->ok());
        $this->assertTrue($pwg->restore('9045550101')->ok());
        $bodies = [];
        Http::assertSent(function (Request $r) use (&$bodies) {
            $bodies[] = $r->body();

            return true;
        });
        $this->assertStringContainsString('<request type="ChangePlan"><mdn>9045550101</mdn><sim>8901260000000001236</sim><newplanID>888</newplanID></request>', $bodies[0]);
        $this->assertStringContainsString('<request type="ChangeBillingCode"><mdn>9045550101</mdn><billingcode>G01POOL500</billingcode></request>', $bodies[1]);
        $this->assertStringContainsString('<request type="Purchase"><mdn>9045550101</mdn><planId>511</planId></request>', $bodies[2]);
        $this->assertStringContainsString('<request type="RemoveHotline"><mdn>9045550101</mdn></request>', $bodies[3]);
        $this->assertSame(4, SupplierCall::where('state_changing', true)->count());

        // With an E911 address: the block PWG's document shows (upper case on plan calls, lower case on AddWFC).
        $a = new \App\Suppliers\Address('1 Main St', 'Apt 2', 'Miami', 'FL', '33101');
        $pwg->changePlan('9045550101', '8901260000000001236', '511', $a);
        $pwg->addWifiCalling('9045550101', '8901260000000001236', $a);
        $bodies = [];
        Http::assertSent(function (Request $r) use (&$bodies) {
            $bodies[] = $r->body();

            return true;
        });
        $this->assertStringContainsString('<newplanID>511</newplanID><E911ADDRESS><STREET1>1 Main St</STREET1><STREET2>Apt 2</STREET2><CITY>Miami</CITY><STATE>FL</STATE><ZIP>33101</ZIP></E911ADDRESS>', $bodies[4]);
        $this->assertStringContainsString('<request type="AddWFC"><mdn>9045550101</mdn><esn>8901260000000001236</esn><e911Address><street1>1 Main St</street1><street2>Apt 2</street2><city>Miami</city><state>FL</state><zip>33101</zip></e911Address></request>', $bodies[5]);

        // Hotline needs the hotline number from the carrier's settings.
        $this->expectException(\RuntimeException::class);
        $pwg->suspend('9045550101');
    }

    public function test_update_e911_and_remove_wifi_calling(): void
    {
        $ok = '<?xml version="1.0"?><wholeSaleApi xmlns="http://www.oss.vcarecorporation.com/oss"><response status="success" type="R"><statusCode>SUCCESS</statusCode></response></wholeSaleApi>';
        Http::fake([self::URL => Http::response($ok)]);
        $this->assertTrue($this->supplier()->updateE911('9045550101', new \App\Suppliers\Address('9 Ocean Dr', null, 'Miami Beach', 'FL', '33139'), '8901260000000001236')->ok());
        Http::assertSent(fn (Request $r) => str_contains($r->body(), '<request type="UpdateE911Address"><mdn>9045550101</mdn><esn>8901260000000001236</esn><e911Address><street1>9 Ocean Dr</street1><city>Miami Beach</city><state>FL</state><zip>33139</zip></e911Address></request>'));

        $this->expectException(NotConfirmedYet::class);
        $this->expectExceptionMessage('ask PWG');
        $this->supplier()->removeWifiCalling('9045550101', '8901260000000001236');
    }

    public function test_adjust_balance_finds_the_running_subscription_then_sends_the_change(): void
    {
        $to = now()->addDays(20)->format('Y-m-d H:i:s');
        $info = '<?xml version="1.0"?><wholeSaleApi xmlns="http://www.oss.vcarecorporation.com/oss"><response status="success" type="GetServiceInfoResponse"><mdn>6192480559</mdn><status>Active</status><BALANCEDETAIL>'
            .'<PURCHASE><BALANCES><UOM>BYTE</UOM><BALANCE>31457280000</BALANCE><VALIDTO>'.$to.'</VALIDTO><VALIDFROM>2026-12-14 02:52:14</VALIDFROM><SUBSCRIPTIONID>2251799891962177</SUBSCRIPTIONID></BALANCES>'
            .'<BALANCES><UOM>SECOND</UOM><BALANCE>1200000</BALANCE><VALIDTO>'.$to.'</VALIDTO><VALIDFROM>2026-12-14 02:52:14</VALIDFROM><SUBSCRIPTIONID>2251799891962177</SUBSCRIPTIONID></BALANCES>'
            .'<PLANCODE>511</PLANCODE><PURCHASEID>2251799891962177</PURCHASEID><TARIFFNAME>1GB</TARIFFNAME></PURCHASE>'
            .'<PURCHASE><BALANCES><UOM>SECOND</UOM><BALANCE>1200000</BALANCE><VALIDTO>0000-00-00 00:00:00</VALIDTO><VALIDFROM>0000-00-00 00:00:00</VALIDFROM><SUBSCRIPTIONID>999</SUBSCRIPTIONID></BALANCES>'
            .'<PLANCODE>511</PLANCODE><PURCHASEID>999</PURCHASEID><TARIFFNAME>1GB</TARIFFNAME></PURCHASE><SUBSCRIBERSTATE>ACTIVE</SUBSCRIBERSTATE></BALANCEDETAIL></response></wholeSaleApi>';
        $ok = '<?xml version="1.0"?><wholeSaleApi xmlns="http://www.oss.vcarecorporation.com/oss"><response status="success" type="WirelessAdjustBalanceResponse"><MDN>6192480559</MDN></response></wholeSaleApi>';
        Http::fake(fn (Request $r) => Http::response(str_contains($r->body(), 'AdjustBalance') ? $ok : $info));

        $r = $this->supplier()->adjustBalance('6192480559', '8901240467150573121', 'minutes', -10);
        $this->assertTrue($r->ok());
        $this->assertSame(19990, $r->get('remaining'));   // 20,000 minutes less 10
        $bodies = [];
        Http::assertSent(function (Request $q) use (&$bodies) {
            $bodies[] = $q->body();

            return true;
        });
        $this->assertStringContainsString('<request type="GetServiceInfo">', $bodies[0]);
        // the running subscription (not the queued one), in seconds
        $this->assertStringContainsString('<request type="AdjustBalance"><mdn>6192480559</mdn><subscriptionId>2251799891962177</subscriptionId><uom>SECOND</uom><amount>-600</amount></request>', $bodies[1]);

        $this->supplier()->adjustBalance('6192480559', '8901240467150573121', 'data_mb', 1024);
        Http::assertSent(fn (Request $q) => str_contains($q->body(), '<uom>BYTE</uom><amount>1073741824</amount>'));

        // No running plan holds texts here: refused without sending a change.
        $before = SupplierCall::where('operation', 'AdjustBalance')->count();
        $none = $this->supplier()->adjustBalance('6192480559', '8901240467150573121', 'messages', 5);
        $this->assertSame(['NO-ACTIVE-PLAN', $before], [$none->errorCode, SupplierCall::where('operation', 'AdjustBalance')->count()]);
    }

    public function test_adjust_expiry_sends_the_date_in_the_chosen_format_and_reads_it_back(): void
    {
        $to = now()->addDays(20)->format('Y-m-d H:i:s');
        $info = fn ($validTo) => '<?xml version="1.0"?><wholeSaleApi xmlns="http://www.oss.vcarecorporation.com/oss"><response status="success" type="GetServiceInfoResponse"><mdn>6192480559</mdn><BALANCEDETAIL>'
            .'<PURCHASE><BALANCES><UOM>BYTE</UOM><BALANCE>1</BALANCE><VALIDTO>'.$validTo.'</VALIDTO><VALIDFROM>2026-12-14 02:52:14</VALIDFROM><SUBSCRIPTIONID>2251799891962177</SUBSCRIPTIONID></BALANCES>'
            .'<BALANCES><UOM>SECOND</UOM><BALANCE>1</BALANCE><VALIDTO>'.$validTo.'</VALIDTO><VALIDFROM>2026-12-14 02:52:14</VALIDFROM><SUBSCRIPTIONID>2251799891962177</SUBSCRIPTIONID></BALANCES>'
            .'<PLANCODE>511</PLANCODE><PURCHASEID>2251799891962177</PURCHASEID><TARIFFNAME>1GB</TARIFFNAME></PURCHASE></BALANCEDETAIL></response></wholeSaleApi>';
        $ok = '<?xml version="1.0"?><wholeSaleApi xmlns="http://www.oss.vcarecorporation.com/oss"><response status="success" type="WirelessAdjustBalanceResponse"><MDN>6192480559</MDN></response></wholeSaleApi>';
        $changed = false;
        Http::fake(function (Request $r) use (&$changed, $info, $ok, $to) {
            if (str_contains($r->body(), 'AdjustBalance')) {
                $changed = true;

                return Http::response($ok);
            }

            return Http::response($info($changed ? '2027-01-20 02:52:14' : $to));
        });

        $r = $this->supplier()->adjustExpiry('6192480559', \Illuminate\Support\Carbon::parse('2027-01-20'), 'm/d/Y');
        $this->assertSame(['2027-01-20 02:52:14', 1], [$r->get('valid_to'), $r->get('subscriptions')]);   // one subscription, sent once
        Http::assertSent(fn (Request $q) => str_contains($q->body(), '<request type="AdjustBalance"><mdn>6192480559</mdn><subscriptionId>2251799891962177</subscriptionId><expiryDate>01/20/2027</expiryDate></request>'));
        $this->assertSame(1, SupplierCall::where('operation', 'AdjustBalance')->count());
    }

    public function test_query_device_keeps_everything_pwg_says_about_the_phone(): void
    {
        Http::fake([self::URL => Http::response('<?xml version="1.0"?><wholeSaleApi xmlns="http://www.oss.vcarecorporation.com/oss"><response status="success" type="QueryDeviceResponse">'
            .'<MODEL>IPHONE 6S (A1633)</MODEL><MANUFACTURER>APPLE</MANUFACTURER><MARKETINGNAME>IPHONE 6S</MARKETINGNAME><NAME>APPLE IPHONE 6S (A1633)</NAME><VOLTECOMPATIBLE>YES</VOLTECOMPATIBLE>'
            .'<WIFICOMPATIBLE>YES</WIFICOMPATIBLE><NETWORKCOMPATIBLE></NETWORKCOMPATIBLE><NETWORKTECHNOLOGY>LTE</NETWORKTECHNOLOGY><VOLTEEMERGENCYCALLING>YES</VOLTEEMERGENCYCALLING>'
            .'<ESIM>NOT AVAILABLE</ESIM><BANDS>LTE FDD BAND 2,LTE FDD BAND 4</BANDS><COMPATIBILITY>VOICE DEVICE FULLY COMPATIBLE</COMPATIBILITY><statusCode>SUCCESS</statusCode></response></wholeSaleApi>')]);
        $r = $this->supplier()->queryDevice('354954073769235');
        $this->assertSame([true, false], [$r->get('supported'), $r->get('esim')]);
        $d = $r->get('details');
        $this->assertSame(['APPLE IPHONE 6S (A1633)', 'VOICE DEVICE FULLY COMPATIBLE', 'LTE FDD BAND 2,LTE FDD BAND 4'], [$d['NAME'], $d['COMPATIBILITY'], $d['BANDS']]);
        $this->assertArrayNotHasKey('NETWORKCOMPATIBLE', $d);   // empty fields left out
        $this->assertArrayNotHasKey('statusCode', $d);
    }

    public function test_esim_profile_gives_the_qr_content_and_keeps_it_out_of_the_masked_log(): void
    {
        Http::fake([self::URL => Http::response('<?xml version="1.0"?><wholeSaleApi xmlns="http://www.oss.vcarecorporation.com/oss"><response status="success" type="GetESIMProfileResponse">'
            .'<statusCode>00</statusCode><description>SUCCESS</description><iccid>8901240347177226293</iccid><activationCode>1$t-mobile.idemia.io$Y3ALS-UEIZ3-8FAPD-FZY72</activationCode>'
            .'<profileType>CONV5GPWGQRID</profileType><matchingId>Y3ALS-UEIZ3-8FAPD-FZY72</matchingId><profileState>RELEASED</profileState><eSimBrand>PWGQR</eSimBrand></response></wholeSaleApi>')]);
        $r = $this->supplier()->esimProfile('8901240347177226293');
        $this->assertSame([true, 'LPA:1$t-mobile.idemia.io$Y3ALS-UEIZ3-8FAPD-FZY72', 'RELEASED'], [$r->get('esim'), $r->get('activation_code'), $r->get('state')]);
        Http::assertSent(fn (Request $q) => str_contains($q->body(), '<request type="GetESIMProfile"><sim>8901240347177226293</sim><eSimBrand>PWGQR</eSimBrand></request>'));
        $logged = json_encode(SupplierCall::where('operation', 'GetESIMProfile')->sole()->response);
        $this->assertStringNotContainsString('Y3ALS', $logged);
    }

    public function test_query_usage_reads_the_data_allowance(): void
    {
        Http::fake([self::URL => Http::response('<?xml version="1.0"?><wholeSaleApi xmlns="http://www.oss.vcarecorporation.com/oss"><response status="success" type="GetQueryUsageResponse">'
            .'<MDN>9045550101</MDN><SIM>8901260000000001236</SIM><ACCOUNTSTATUS>ACTIVE</ACCOUNTSTATUS><SOC>WHOADJTH2</SOC><TYPE>HOME</TYPE><LIMIT>1 GB </LIMIT><USED>0 B </USED>'
            .'<USAGESTATUS>ACTIVE</USAGESTATUS><STATUSCODE>SUCCESS</STATUSCODE></response></wholeSaleApi>')]);
        $r = $this->supplier()->queryUsage('9045550101');
        $this->assertSame(['ACTIVE', 'WHOADJTH2', 'HOME', '1 GB', '0 B', 'ACTIVE'], array_values($r->data));
        Http::assertSent(fn (Request $q) => str_contains($q->body(), '<request type="QueryUsage"><mdn>9045550101</mdn></request>'));
        $this->assertSame(0, SupplierCall::where('state_changing', true)->count());
    }

    public function test_line_change_requests_follow_pwgs_document(): void
    {
        $ok = '<?xml version="1.0"?><wholeSaleApi xmlns="http://www.oss.vcarecorporation.com/oss"><response status="success" type="R"><statusCode>SUCCESS</statusCode></response></wholeSaleApi>';
        $mdn = '<?xml version="1.0"?><wholeSaleApi xmlns="http://www.oss.vcarecorporation.com/oss"><response status="success" type="SwapMDNResponse"><NewMDN>4042042340</NewMDN></response></wholeSaleApi>';
        $hlr = '<?xml version="1.0"?><wholeSaleApi xmlns="http://www.oss.vcarecorporation.com/oss"><response status="success" type="GetQueryHLRResponse"><mdn>9045550101</mdn><sim>8901260000000001236</sim>'
            .'<IMEI>356938035643809</IMEI><IMSI>310260856401305</IMSI><SIMSTATUS>INUSE</SIMSTATUS><socs><soc>CAMEL</soc></socs><socs><soc>CLW</soc></socs></response></wholeSaleApi>';
        Http::fake(fn (Request $r) => Http::response(str_contains($r->body(), 'SwapMDN') ? $mdn : (str_contains($r->body(), 'QueryHLR') ? $hlr : $ok)));
        $pwg = $this->supplier();
        $a = new \App\Suppliers\Address('1 Main St', null, 'Miami', 'FL', '33101');

        $this->assertSame('8901260000000009999', $pwg->swapSim('9045550101', '8901260000000001236', '8901260000000009999')->data['iccid']);
        $this->assertSame('4042042340', $pwg->changeNumber('9045550101', '8901260000000001236', '33101')->data['msisdn']);
        $this->assertTrue($pwg->deactivate('9045550101', '8901260000000001236')->ok());
        $this->assertTrue($pwg->reconnect('9045550101', '8901260000000001236', '511', '33101', 'G01POOL500', $a)->ok());
        $this->assertSame(['356938035643809', 'INUSE', ['CAMEL', 'CLW']], array_values(array_intersect_key($pwg->queryHlr('9045550101', '8901260000000001236')->data, array_flip(['imei', 'sim_status', 'features']))));
        $pwg->resetVoicemail('9045550101', '8901260000000001236');
        $pwg->voicemailLanguage('9045550101', '8901260000000001236', 'es');
        $pwg->cancelDeviceLocation('9045550101', '8901260000000001236');
        $bodies = [];
        Http::assertSent(function (Request $r) use (&$bodies) {
            $bodies[] = $r->body();

            return true;
        });
        $this->assertStringContainsString('<request type="SwapESN"><mdn>9045550101</mdn><newesn>8901260000000009999</newesn><oldesn>8901260000000001236</oldesn></request>', $bodies[0]);
        $this->assertStringContainsString('<request type="SwapMDN"><mdn>9045550101</mdn><sim>8901260000000001236</sim><newZip>33101</newZip></request>', $bodies[1]);
        $this->assertStringContainsString('<request type="Disconnect"><mdn>9045550101</mdn><ESN>8901260000000001236</ESN></request>', $bodies[2]);
        $this->assertStringContainsString('<request type="Reconnect"><mdn>9045550101</mdn><ESN>8901260000000001236</ESN><plan>511</plan><zip>33101</zip><BillingCode>G01POOL500</BillingCode><E911ADDRESS><STREET1>1 Main St</STREET1><CITY>Miami</CITY><STATE>FL</STATE><ZIP>33101</ZIP></E911ADDRESS></request>', $bodies[3]);
        $this->assertStringContainsString('<request type="QueryHLR"><mdn>9045550101</mdn><sim>8901260000000001236</sim></request>', $bodies[4]);
        $this->assertStringContainsString('<request type="ResetVoicemailPassword"><mdn>9045550101</mdn><sim>8901260000000001236</sim></request>', $bodies[5]);
        $this->assertStringContainsString('<request type="ResetVoicemailLanguage"><mdn>9045550101</mdn><sim>8901260000000001236</sim><language>SPAN</language></request>', $bodies[6]);
        $this->assertStringContainsString('<request type="CancelDeviceLocation"><mdn>9045550101</mdn><esn>8901260000000001236</esn></request>', $bodies[7]);
        $this->assertSame(7, SupplierCall::where('state_changing', true)->count());   // QueryHLR is a query
    }

    public function test_lookup_command_is_read_only_and_prints_plain_data(): void
    {
        config(['suppliers.pwg' => $this->config() + ['driver' => 'live', 'network' => 'tmo']]);
        Http::fake([self::URL => Http::response(self::QUERY_SIM_OK)]);

        $this->artisan('supplier:lookup', ['supplier' => 'pwg', 'what' => 'sim', 'value' => '8901260000000001236'])
            ->expectsOutputToContain('Outcome: success')
            ->expectsOutputToContain('activation_eligible')
            ->expectsOutputToContain('04742099')
            ->assertSuccessful();

        // Shown to staff, but the log keeps it masked.
        $this->assertSame('***', SupplierCall::sole()->response['PUK1']);
    }
}

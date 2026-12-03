<?php

namespace Tests\Unit;

use App\Suppliers\CallLog;
use PHPUnit\Framework\TestCase;

class CallLogMaskTest extends TestCase
{
    public function test_masks_identifiers_and_hides_personal_data_at_any_depth(): void
    {
        $masked = CallLog::mask([
            'msisdn' => '9045550101',
            'imei' => '350000000000001',
            'plan_soc' => 'PLAN10',
            'zip' => '32225',
            'e911AddressStreet1' => '1 Main St',
            'data' => ['accountId' => 'ACC12345', 'customer' => ['firstName' => 'Ann', 'pin' => '1234']],
            'empty' => null,
        ]);

        $this->assertSame('******0101', $masked['msisdn']);
        $this->assertSame('***********0001', $masked['imei']);
        $this->assertSame('PLAN10', $masked['plan_soc']);
        $this->assertSame('32225', $masked['zip']);
        $this->assertSame('***', $masked['e911AddressStreet1']);
        $this->assertSame('****2345', $masked['data']['accountId']);
        $this->assertSame('***', $masked['data']['customer']['firstName']);
        $this->assertSame('***', $masked['data']['customer']['pin']);
        $this->assertNull($masked['empty']);
    }
}

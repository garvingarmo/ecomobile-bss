<?php

namespace Tests\Unit;

use App\Support\Fmt;
use PHPUnit\Framework\TestCase;

class FmtTest extends TestCase
{
    public function test_data_money_and_allowance_in_plain_words(): void
    {
        $this->assertSame(['1 GB', '30,000 MB', '–', '$10.00', '–'], [Fmt::data(1024), Fmt::data(30000), Fmt::data(null), Fmt::money(1000), Fmt::money(null)]);

        $plan = (object) ['unlimited_talk' => true, 'unlimited_text' => true, 'unlimited_data' => false, 'talk_minutes' => null, 'texts' => null,
            'data_mb' => 30000, 'high_speed_mb' => 1024, 'after_high_speed' => '128 kbps'];
        $this->assertSame('Unlimited talk and text · 1 GB high speed, then 128 kbps', Fmt::allowance($plan));

        $suspend = (object) ['unlimited_talk' => false, 'unlimited_text' => false, 'unlimited_data' => false, 'talk_minutes' => 1, 'texts' => 0, 'data_mb' => 0, 'high_speed_mb' => null];
        $this->assertSame('1 min talk · 0 texts · no data', Fmt::allowance($suspend));
    }

    public function test_one_colour_per_meaning(): void
    {
        $this->assertSame(['ok', 'ok', 'warn', 'warn', 'bad', 'bad', 'warn', 'info', 'neutral'],
            array_map([Fmt::class, 'tone'], ['live', 'active', 'draft', 'unconfirmed', 'retired', 'down', 'warn', 'info', 'whatever']));
    }
}

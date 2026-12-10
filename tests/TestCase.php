<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /** Waits the Telgoo5 rate limit asked for, in seconds (tests never really wait). @var list<float> */
    protected array $telgoo5Waits = [];

    /** Waits before resending a PWG request refused as a duplicate transaction. @var list<float> */
    protected array $pwgWaits = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->telgoo5Waits = [];
        \App\Telgoo5\Client::$sleep = function (float $s): void {
            $this->telgoo5Waits[] = $s;
        };
        $this->pwgWaits = [];
        \App\Suppliers\Pwg\Client::$sleep = function (float $s): void {
            $this->pwgWaits[] = $s;
        };
    }
}

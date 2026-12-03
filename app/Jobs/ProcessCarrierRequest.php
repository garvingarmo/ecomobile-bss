<?php

namespace App\Jobs;

use App\Carriers\RequestQueue;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Sends one stored carrier request (App\Carriers\RequestQueue::process). */
class ProcessCarrierRequest implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public readonly int $requestId) {}

    public function handle(RequestQueue $queue): void
    {
        $queue->process($this->requestId);
    }
}

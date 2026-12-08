<?php

namespace App\Jobs;

use App\Models\Order;
use App\Orders\OrderService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Activates a queued (API) order right after its answer was sent. The order watch runs any it missed. */
class RunOrder implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public readonly int $orderId) {}

    public function handle(OrderService $orders): void
    {
        if ($order = Order::find($this->orderId)) {
            $orders->runQueued($order);
        }
    }
}

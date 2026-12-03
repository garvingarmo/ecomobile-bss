<?php

namespace App\Http\Controllers\Staff;

use App\Models\Sim;
use App\Models\SupplierCall;
use App\Support\HealthCheck;
use Illuminate\View\View;

class HomeController
{
    public function home(HealthCheck $health): View
    {
        $checks = $health->run();

        return view('staff.home', [
            'problems' => array_values(array_filter($checks, fn ($c) => ! $c['ok'])),
            'checks' => count($checks),
            'sims' => Sim::query()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status'),
            'calls24h' => SupplierCall::where('created_at', '>=', now()->subDay())->count(),
            'failed24h' => SupplierCall::where('created_at', '>=', now()->subDay())->whereIn('outcome', ['failed', 'unknown'])->count(),
        ]);
    }

    public function health(HealthCheck $health): View
    {
        return view('staff.health', ['checks' => $health->run()]);
    }
}

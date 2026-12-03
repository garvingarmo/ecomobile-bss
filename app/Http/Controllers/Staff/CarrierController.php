<?php

namespace App\Http\Controllers\Staff;

use App\Carriers\Functions;
use App\Models\Carrier;
use App\Models\CarrierFunction;
use App\Models\CarrierRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

/** Settings → Carriers: the standard carrier record (docs/carrier-structure.md). Changes: admin. */
class CarrierController
{
    public function index(): View
    {
        $queue = CarrierRequest::query()->selectRaw('carrier, status, count(*) as n')
            ->whereIn('status', ['waiting', 'sending', 'unclear'])->groupBy('carrier', 'status')->get()
            ->groupBy('carrier')->map(fn ($rows) => $rows->pluck('n', 'status'));

        return view('staff.carriers.index', [
            'carriers' => Carrier::withCount('plans')->orderBy('id')->get(),
            'queue' => $queue,
        ]);
    }

    public function show(Carrier $carrier): View
    {
        return view('staff.carriers.show', [
            'carrier' => $carrier,
            'environments' => $carrier->environments()->orderBy('name')->get(),
            'functions' => $carrier->functions()->get()->keyBy('function'),
            'labels' => Functions::ALL,
            'queue' => CarrierRequest::where('carrier', $carrier->code)->whereIn('status', ['waiting', 'sending', 'unclear'])
                ->selectRaw('status, count(*) as n, min(created_at) as oldest')->groupBy('status')->get()->keyBy('status'),
            'settingKeys' => array_keys(Carrier::DEFAULT_SETTINGS),
        ]);
    }

    public function status(Request $request, Carrier $carrier): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', 'in:'.implode(',', Carrier::STATUSES)],
            'reason' => ['required', 'string', 'min:5', 'max:255'],
        ]);
        $old = $carrier->status;
        $carrier->update(['status' => $data['status']]);
        Log::warning('Carrier status changed', ['carrier' => $carrier->code, 'from' => $old, 'to' => $data['status'],
            'by' => $request->user()->email, 'reason' => $data['reason']]);

        return back()->with('ok', "{$carrier->name}: status {$old} → {$data['status']}.".
            (in_array($data['status'], ['live', 'sandbox'], true) ? ' Waiting requests go out within a minute.' : ' New requests will wait in the queue.'));
    }

    public function settings(Request $request, Carrier $carrier): RedirectResponse
    {
        $rules = [];
        foreach (array_keys(Carrier::DEFAULT_SETTINGS) as $key) {
            $rules[$key] = ['required', 'integer', 'min:0', 'max:100000'];
        }
        $data = array_map('intval', $request->validate($rules + ['notes' => ['nullable', 'string', 'max:5000']]));
        $carrier->update(['settings' => array_diff_key($data, ['notes' => 1]), 'notes' => $request->input('notes')]);
        Log::info('Carrier settings changed', ['carrier' => $carrier->code, 'by' => $request->user()->email]);

        return back()->with('ok', 'Settings saved.');
    }

    public function function(Request $request, Carrier $carrier, string $function): RedirectResponse
    {
        abort_unless(array_key_exists($function, Functions::ALL), 404);
        $f = CarrierFunction::firstOrCreate(['carrier_id' => $carrier->id, 'function' => $function],
            ['changes' => Functions::changes($function), 'offered' => false]);
        $data = $request->validate(['enabled' => ['required', 'boolean'], 'carrier_call' => ['nullable', 'string', 'max:150']]);
        $f->update(['enabled' => (bool) $data['enabled']] + ($request->filled('carrier_call') ? ['carrier_call' => $data['carrier_call'], 'offered' => true] : []));
        Log::info('Carrier function changed', ['carrier' => $carrier->code, 'function' => $function, 'enabled' => $f->enabled, 'by' => $request->user()->email]);

        return back()->with('ok', Functions::label($function).($f->enabled ? ' switched on.' : ' switched off.'));
    }
}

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
            'lastCalls' => $this->lastCalls($carrier),
            'recentCalls' => \App\Models\SupplierCall::where('supplier', $carrier->code)->orderByDesc('id')->limit(10)->get(),
        ]);
    }

    /** function => the latest call to the carrier for it (by the carrier's call names), or null. */
    private function lastCalls(Carrier $carrier): array
    {
        $latest = \App\Models\SupplierCall::where('supplier', $carrier->code)
            ->whereIn('id', \App\Models\SupplierCall::where('supplier', $carrier->code)->selectRaw('max(id)')->groupBy('operation'))
            ->get()->keyBy(fn ($c) => strtolower($c->operation));
        $out = [];
        foreach ($carrier->functions()->get() as $f) {
            $names = array_map(fn ($n) => strtolower(trim($n)), preg_split('/[,\/]+/', (string) $f->carrier_call) ?: []);
            $out[$f->function] = collect($names)->map(fn ($n) => $latest[$n] ?? null)->filter()->sortByDesc('id')->first();
        }

        return $out;
    }

    /** Contacts at the carrier (support, escalation, account manager). Admin. */
    public function contacts(Request $request, Carrier $carrier): RedirectResponse
    {
        $data = $request->validate([
            'contacts' => ['array', 'max:10'],
            'contacts.*.role' => ['nullable', 'string', 'max:60'], 'contacts.*.name' => ['nullable', 'string', 'max:100'],
            'contacts.*.email' => ['nullable', 'email', 'max:150'], 'contacts.*.phone' => ['nullable', 'string', 'max:40'],
            'contacts.*.notes' => ['nullable', 'string', 'max:255'],
        ]);
        $rows = array_values(array_filter(array_map(fn ($r) => array_map(fn ($v) => $v === null ? null : trim($v), $r), $data['contacts'] ?? []),
            fn ($r) => ($r['name'] ?? '') !== '' || ($r['email'] ?? '') !== '' || ($r['phone'] ?? '') !== ''));
        $carrier->update(['contacts' => $rows]);

        return back()->with('ok', 'Contacts saved.');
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

    /** Who creates this carrier's new lines: the BSS directly, or Telgoo5 (owner, Dec 8 2026: Telgoo5 first). */
    public function handledBy(Request $request, Carrier $carrier): RedirectResponse
    {
        $data = $request->validate(['handled_by' => ['required', 'in:bss,telgoo5'], 'reason' => ['required', 'string', 'min:5', 'max:255']]);
        $old = $carrier->handled_by;
        $carrier->update(['handled_by' => $data['handled_by']]);
        Log::warning('Carrier activations moved', ['carrier' => $carrier->code, 'from' => $old, 'to' => $data['handled_by'],
            'by' => $request->user()->email, 'reason' => $data['reason']]);
        $t5 = app(\App\Telgoo5\Activation::class);

        return back()->with('ok', "{$carrier->name}: new lines are now created by ".($data['handled_by'] === 'bss' ? 'the BSS directly.' : 'Telgoo5'
            .($t5->routes($carrier) ? '.' : ' once "New activations through Telgoo5" is on (Integrations > Telgoo5)'.(\App\Telgoo5\Activation::code($carrier) ? '.' : ' and this carrier has a Telgoo5 code.'))));
    }

    public function settings(Request $request, Carrier $carrier): RedirectResponse
    {
        $rules = [];
        foreach (array_keys(Carrier::DEFAULT_SETTINGS) as $key) {
            $rules[$key] = in_array($key, Carrier::TEXT_SETTINGS, true)
                ? ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9 ()+._-]*$/'] : ['required', 'integer', 'min:0', 'max:100000'];
        }
        $data = $request->validate($rules + ['notes' => ['nullable', 'string', 'max:5000']]);
        foreach ($data as $key => $value) {
            $data[$key] = in_array($key, Carrier::TEXT_SETTINGS, true) ? trim((string) $value) : (int) $value;
        }
        $carrier->update(['settings' => array_diff_key($data, ['notes' => 1]), 'notes' => $request->input('notes')]);
        Log::info('Carrier settings changed', ['carrier' => $carrier->code, 'by' => $request->user()->email]);

        return back()->with('ok', 'Settings saved.');
    }

    public function function(Request $request, Carrier $carrier, string $function): RedirectResponse
    {
        abort_unless(array_key_exists($function, Functions::ALL), 404);
        if ($request->boolean('enabled') && Functions::built($carrier->code, $function) === null) {
            return back()->withErrors(['function' => Functions::label($function).' is not built for '.$carrier->name.' yet.']);
        }
        $f = CarrierFunction::firstOrCreate(['carrier_id' => $carrier->id, 'function' => $function],
            ['changes' => Functions::changes($function), 'offered' => false]);
        $data = $request->validate(['enabled' => ['required', 'boolean'], 'carrier_call' => ['nullable', 'string', 'max:150']]);
        $f->update(['enabled' => (bool) $data['enabled']] + ($request->filled('carrier_call') ? ['carrier_call' => $data['carrier_call'], 'offered' => true] : []));
        Log::info('Carrier function changed', ['carrier' => $carrier->code, 'function' => $function, 'enabled' => $f->enabled, 'by' => $request->user()->email]);

        return back()->with('ok', Functions::label($function).($f->enabled ? ' switched on.' : ' switched off.'));
    }
}

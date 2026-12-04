<?php

namespace App\Http\Controllers\Staff;

use App\Models\ServiceZip;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

/** The ZIP service area: a ZIP must be listed and on before a line can be activated there. */
class ServiceAreaController
{
    public function index(Request $request): View
    {
        $q = trim((string) $request->query('q', ''));

        return view('staff.service-area', [
            'q' => $q,
            'zips' => $q === '' ? collect() : ServiceZip::where('zip', 'like', $q.'%')->orWhere('city', 'like', $q.'%')
                ->orWhere('state', strtoupper($q))->orderBy('zip')->limit(100)->get(),
            'byState' => ServiceZip::selectRaw('state, count(*) as n, sum(case when active then 1 else 0 end) as on_n')->groupBy('state')->orderBy('state')->get(),
            'total' => ServiceZip::count(),
        ]);
    }

    public function toggle(Request $request, ServiceZip $zip): RedirectResponse
    {
        $request->validate(['reason' => ['required', 'string', 'min:5', 'max:255']]);
        $zip->update(['active' => ! $zip->active]);
        Log::warning('Service ZIP switched', ['zip' => $zip->zip, 'active' => $zip->active, 'by' => $request->user()->email, 'reason' => $request->input('reason')]);

        return back()->with('ok', "{$zip->zip} switched ".($zip->active ? 'on' : 'off').'.');
    }
}

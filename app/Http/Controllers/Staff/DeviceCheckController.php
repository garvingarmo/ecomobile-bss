<?php

namespace App\Http\Controllers\Staff;

use App\Carriers\Functions;
use App\Lines\LineProblem;
use App\Lines\LineService;
use App\Models\Carrier;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Inventory → Device check (owner, Dec 14 2026): an IMEI checked against a carrier (PWG QueryDevice), read only:
 * compatibility, VoLTE and 911, Wi-Fi Calling, eSIM, 5G, bands. CSR and Inventory staff.
 */
class DeviceCheckController
{
    public function form(): View
    {
        return view('staff.devices.check', ['carriers' => self::carriers()]);
    }

    public function check(Request $request, LineService $lines): View
    {
        $request->merge(['imei' => preg_replace('/\D/', '', (string) $request->input('imei'))]);
        $carriers = self::carriers();
        $d = $request->validate(['imei' => ['required', 'regex:/^\d{14,16}$/'], 'carrier' => ['required', Rule::in($carriers->pluck('code')->all())]],
            ['imei.regex' => 'Enter the 15-digit IMEI (dial *#06# on the phone).', 'carrier.in' => 'Choose a carrier.']);
        $carrier = $carriers->firstWhere('code', $d['carrier']);
        $view = ['carriers' => $carriers, 'imei' => $d['imei'], 'chosen' => $carrier->code];
        try {
            return view('staff.devices.check', $view + ['device' => $lines->deviceCheck($carrier, $d['imei'])]);
        } catch (LineProblem $e) {
            return view('staff.devices.check', $view + ['error' => $e->getMessage()]);
        }
    }

    /** Carriers whose device check is built (switched on or not: a switched-off one says so when used). */
    private static function carriers()
    {
        return Carrier::whereIn('status', ['live', 'sandbox'])->orderBy('name')->get()
            ->filter(fn (Carrier $c) => Functions::built($c->code, 'device_check') !== null)->values();
    }
}

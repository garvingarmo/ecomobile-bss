<?php

namespace App\Http\Controllers\Staff;

use App\Inventory\Iccid;
use App\Inventory\SimCodes;
use App\Inventory\SimInventory;
use App\Suppliers\Suppliers;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;
use Throwable;

/** SIM look-up at the aggregator, and a SIM's codes (PIN / PUK) with an access record. */
class SimController
{
    /** Aggregators connected live (the ones a look-up can ask). */
    public static function liveSuppliers(): array
    {
        return array_keys(array_filter(config('suppliers'), fn ($s) => ($s['driver'] ?? 'fake') === 'live'));
    }

    public function lookupForm(): View
    {
        return view('staff.sims.lookup', ['suppliers' => self::liveSuppliers()]);
    }

    public function lookup(Request $request, SimInventory $inventory, Suppliers $suppliers): View
    {
        $data = $request->validate(['iccid' => ['required', 'string', 'max:30'], 'supplier' => ['nullable', 'string', 'max:20']]);
        $iccid = Iccid::clean($data['iccid']);
        $view = ['suppliers' => self::liveSuppliers(), 'iccid' => $data['iccid'], 'supplier' => $data['supplier'] ?? null];

        if ($iccid === null) {
            return view('staff.sims.lookup', $view + ['error' => 'That is not an ICCID (18 to 22 digits starting with 89).']);
        }

        $sim = $inventory->find($iccid);
        $code = $data['supplier'] ?: $sim?->supplier;
        $view['inventory'] = $sim ? $inventory->lookup($iccid) : null;

        if ($code === null) {
            return view('staff.sims.lookup', $view + ['error' => 'This SIM is not in inventory: choose the aggregator to ask.']);
        }
        if (! in_array($code, self::liveSuppliers(), true)) {
            return view('staff.sims.lookup', $view + ['error' => "Aggregator {$code} is not connected live."]);
        }

        try {
            $result = $suppliers->get($code)->querySim($iccid);
        } catch (Throwable $e) {
            return view('staff.sims.lookup', $view + ['error' => $e->getMessage()]);
        }

        // Codes are not shown here: they have their own page, with an access record.
        $data = array_diff_key($result->data, array_flip(['puk1', 'puk2', 'pin1', 'pin2']));

        return view('staff.sims.lookup', $view + ['asked' => $code, 'result' => $result, 'data' => $data]);
    }

    public function codesForm(): View
    {
        return view('staff.sims.codes', ['suppliers' => self::liveSuppliers()]);
    }

    public function codes(Request $request, SimCodes $codes): View
    {
        $data = $request->validate([
            'iccid' => ['required', 'string', 'max:30'],
            'reason' => ['required', 'string', 'min:5', 'max:255'],
            'supplier' => ['nullable', 'string', 'max:20'],
        ]);
        $by = $request->user()->name.' <'.$request->user()->email.'>';
        $view = ['suppliers' => self::liveSuppliers(), 'iccid' => $data['iccid'], 'reason' => $data['reason'], 'supplier' => $data['supplier'] ?? null];

        try {
            $result = ! empty($data['supplier']) && in_array($data['supplier'], self::liveSuppliers(), true)
                ? $codes->live($data['supplier'], $data['iccid'], $by, $data['reason'])
                : $codes->get($data['iccid'], $by, $data['reason']);
        } catch (InvalidArgumentException $e) {
            return view('staff.sims.codes', $view + ['error' => $e->getMessage()]);
        } catch (Throwable $e) {
            return view('staff.sims.codes', $view + ['error' => 'The aggregator could not be asked: '.$e->getMessage()]);
        }

        return view('staff.sims.codes', $view + ['result' => $result]);
    }
}

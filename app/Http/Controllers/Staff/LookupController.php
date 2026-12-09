<?php

namespace App\Http\Controllers\Staff;

use App\Models\Customer;
use App\Models\Line;
use App\Telgoo5\Bridge;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Customer lookup (owner, Dec 9 2026): one box for every customer, run by the BSS or still by Telgoo5. Finds by phone
 * number, SIM, IMEI, account (EM…), Telgoo5 enrollment, or name / email / address (a list to pick from). A BSS customer
 * shows its account, lines, history and wallet with every action; a customer only in Telgoo5 opens the Telgoo5 view.
 */
class LookupController
{
    public function index(Request $request, Bridge $bridge): View|RedirectResponse
    {
        $q = trim((string) ($request->validate(['q' => ['nullable', 'string', 'max:80'], 'line' => ['nullable', 'integer']])['q'] ?? ''));
        $out = ['q' => $q, 'kind' => null, 'customers' => collect(), 'customer' => null, 'line' => null, 'telgoo5' => false];
        if ($q === '') {
            return view('staff.lookup', $out);
        }
        $digits = preg_replace('/\D/', '', $q);
        $upper = strtoupper(preg_replace('/[\s\-().+]/', '', $q));
        [$kind, $line, $customers] = match (true) {
            strlen($digits) === 15 && ctype_digit($upper) => ['IMEI', Line::where('imei', $digits)->latest('id')->first(), collect()],
            (bool) preg_match('/^\d{18,22}F?$/', $upper) => ['SIM', Line::where('iccid', rtrim($digits, 'F'))->latest('id')->first(), collect()],
            Bridge::ten($upper) !== '' && ctype_digit($upper) => ['phone number', Line::where('msisdn', Bridge::ten($upper))->latest('id')->first(), collect()],
            (bool) preg_match('/^EM\d+$/', $upper) => ['account', null, Customer::where('account_number', $upper)->get()],
            (bool) preg_match('/^[A-Z]{1,6}\d{3,12}$/', $upper) => ['enrollment', Line::where('t5_enrollment_id', $upper)->latest('id')->first(),
                Customer::where('t5_enrollment_id', $upper)->get()],
            default => ['name, email or address', null, self::byText($q)],
        };
        $out['kind'] = $kind;
        if ($line) {
            return redirect()->route('staff.lookup.show', ['customer' => $line->customer_id, 'line' => $line->id, 'q' => $q]);
        }
        if ($customers->count() === 1) {
            return redirect()->route('staff.lookup.show', ['customer' => $customers->first()->id, 'q' => $q]);
        }
        if ($customers->isNotEmpty()) {
            return view('staff.lookup', ['customers' => $customers->load('lines')] + $out);
        }
        // not in the BSS: a Telgoo5 customer not loaded yet
        if ($bridge->on() && in_array($kind, ['phone number', 'SIM', 'enrollment'], true)) {
            return redirect()->route('staff.telgoo5.lookup', ['q' => $q]);
        }

        return view('staff.lookup', $out);
    }

    /** The customer: account, lines (the one found first), history and wallet; every action is on the line and account pages. */
    public function show(Request $request, Customer $customer): View
    {
        $customer->load(['lines.plan', 'lines.carrier', 'contacts', 'addresses']);
        $line = $request->filled('line') ? $customer->lines->firstWhere('id', (int) $request->query('line')) : $customer->lines->sortBy(fn ($l) => $l->status === 'active' ? 0 : 1)->first();

        return view('staff.lookup-show', ['q' => (string) $request->query('q', ''), 'customer' => $customer, 'line' => $line,
            'events' => $line ? $line->events()->limit(15)->get() : collect(),
            'wallet' => $customer->walletEntries()->limit(10)->get()]);
    }

    /** Name, email, contact phone, or service address (part of it). */
    private static function byText(string $q)
    {
        $like = '%'.mb_strtolower($q).'%';
        $name = DB::getDriverName() === 'sqlite' ? "first_name || ' ' || last_name" : "concat(first_name, ' ', last_name)";

        return Customer::where(fn ($w) => $w->whereRaw("lower({$name}) like ?", [$like])->orWhereRaw('lower(business_name) like ?', [$like])
            ->orWhereRaw('lower(email) like ?', [$like])->orWhereRaw('lower(address1) like ?', [$like])->orWhereRaw('lower(city) like ?', [$like])
            ->orWhere('zip', $q))->orderBy('last_name')->limit(50)->get();
    }
}

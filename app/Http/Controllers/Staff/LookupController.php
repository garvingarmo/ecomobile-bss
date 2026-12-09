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
 * Customers (owner, Dec 9 2026: Customer lookup and Customers merged into one page). Customer lookup: one box for every customer, run by the BSS or still by Telgoo5. Finds by phone
 * number, SIM, IMEI, account number (digits; or the Telgoo5 account number), Telgoo5 enrollment, or name / email / address (a list to pick from). A BSS customer
 * shows its account, lines, history and wallet with every action; a customer only in Telgoo5 opens the Telgoo5 view.
 */
class LookupController
{
    public function index(Request $request, Bridge $bridge): View|RedirectResponse
    {
        $q = trim((string) ($request->validate(['q' => ['nullable', 'string', 'max:80'], 'line' => ['nullable', 'integer']])['q'] ?? ''));
        $out = ['q' => $q, 'kind' => null, 'matches' => null, 'customers' => null];
        if ($q === '') {
            // no search: every BSS account, newest first
            return view('staff.customers.index', ['customers' => Customer::query()->withCount('lines')->orderByDesc('id')->paginate(50)->withQueryString()] + $out);
        }
        $digits = preg_replace('/\D/', '', $q);
        $upper = strtoupper(preg_replace('/[\s\-().+]/', '', $q));
        [$kind, $line, $customers] = match (true) {
            strlen($digits) === 15 && ctype_digit($upper) => ['IMEI', Line::where('imei', $digits)->latest('id')->first(), collect()],
            (bool) preg_match('/^\d{18,22}F?$/', $upper) => ['SIM', Line::where('iccid', rtrim($digits, 'F'))->latest('id')->first(), collect()],
            Bridge::ten($upper) !== '' && ctype_digit($upper) => ['phone number', Line::where('msisdn', Bridge::ten($upper))->latest('id')->first(), collect()],
            ($acct = Customer::accountQuery($upper)) !== null && strlen($acct) < 10 => ['account', null,
                Customer::where('account_number', $acct)->orWhere('t5_account_number', $acct)->get()],
            (bool) preg_match('/^[A-Z]{1,6}\d{3,12}$/', $upper) => ['enrollment', Line::where('t5_enrollment_id', $upper)->latest('id')->first(),
                Customer::where('t5_enrollment_id', $upper)->get()],
            default => ['name, email or address', null, self::byText($q)],
        };
        $out['kind'] = $kind;
        if ($line) {
            return redirect()->route('staff.customers.show', ['customer' => $line->customer_id, 'tab' => 'lines', 'line' => $line->id]);
        }
        if ($customers->count() === 1) {
            return redirect()->route('staff.customers.show', $customers->first()->id);
        }
        if ($customers->isNotEmpty()) {
            return view('staff.customers.index', ['matches' => $customers->load('lines')] + $out);
        }
        // not in the BSS yet: a Telgoo5 customer (one profile for everyone, owner Dec 9 2026). Its BSS copy is made now,
        // flagged as run by Telgoo5, and the same profile opens; its actions go to Telgoo5.
        if ($bridge->on() && in_array($kind, ['phone number', 'SIM', 'enrollment'], true)) {
            try {
                $d = $bridge->info(match ($kind) {
                    'SIM' => ['sim' => rtrim($upper, 'F')],
                    'enrollment' => ['enrollment_id' => $upper],
                    default => ['mdn' => Bridge::ten($upper)],
                });
            } catch (\App\Telgoo5\Unavailable $e) {
                return view('staff.customers.index', ['matches' => collect(), 'error' => 'Telgoo5 did not answer: '.$e->getMessage()] + $out);
            }
            if ($d !== null) {
                try {
                    $line = app(\App\Telgoo5\Mirror::class)->sync($d, $request->user()->name.' <'.$request->user()->email.'> (lookup)');
                } catch (\Throwable $e) {
                    report($e);

                    return view('staff.customers.index', ['matches' => collect(), 'error' => 'Found in Telgoo5, but its copy could not be made in the BSS ('
                        .mb_substr($e->getMessage(), 0, 200).'). Telgoo5\'s own view: '.route('staff.telgoo5.lookup', ['q' => $q])] + $out);
                }

                return redirect()->route('staff.customers.show', ['customer' => $line->customer_id, 'tab' => 'lines', 'line' => $line->id]);
            }
        }

        // last: past customers who had this number (Telgoo5 reuses numbers, so it is checked after the line in service)
        if ($kind === 'phone number') {
            $past = Customer::whereIn('id', Line::where('t5_data->former_mdn', Bridge::ten($upper))->select('customer_id'))->get();
            if ($past->count() === 1) {
                return redirect()->route('staff.customers.show', $past->first()->id);
            }
            if ($past->isNotEmpty()) {
                return view('staff.customers.index', ['matches' => $past->load('lines')] + $out);
            }
        }

        return view('staff.customers.index', ['matches' => collect()] + $out);
    }

    /** The customer: account, lines (the one found first), history and wallet; every action is on the line and account pages. */
    /** One profile for every BSS customer (owner, Dec 9 2026): the lookup opens the customer profile, on the line found. */
    public function show(Request $request, Customer $customer): \Illuminate\Http\RedirectResponse
    {
        return redirect()->route('staff.customers.show', array_filter([$customer->id, 'tab' => $request->filled('line') ? 'lines' : null, 'line' => $request->query('line')]));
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

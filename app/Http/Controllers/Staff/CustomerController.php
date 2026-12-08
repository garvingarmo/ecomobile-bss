<?php

namespace App\Http\Controllers\Staff;

use App\Customers\CustomerForm;
use App\Lines\LineProblem;
use App\Lines\LineService;
use App\Models\Carrier;
use App\Models\Customer;
use App\Models\Line;
use App\Models\Plan;
use App\Models\SensitiveAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Support\Settings;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Customer accounts. View and show the PIN (logged): csr; create, edit, activate a line: admin. */
class CustomerController
{
    public function index(Request $request): View
    {
        $q = trim((string) ($request->validate(['q' => ['nullable', 'string', 'max:60']])['q'] ?? ''));

        return view('staff.customers.index', ['q' => $q, 'customers' => self::search($q)->withCount('lines')->paginate(50)->withQueryString()]);
    }

    /** By account number, name, contact phone, email, or a line's number or SIM. */
    public static function search(string $q)
    {
        $digits = preg_replace('/\D/', '', $q);

        return Customer::query()
            ->when($q !== '', fn ($query) => $query->where(function ($w) use ($q, $digits) {
                $w->where('account_number', strtoupper($q))->orWhere('email', strtolower($q))
                    ->orWhereRaw('lower('.(DB::getDriverName() === 'sqlite' ? "first_name || ' ' || last_name" : "concat(first_name, ' ', last_name)").') like ?', ['%'.mb_strtolower($q).'%']);
                if (strlen($digits) >= 4) {
                    $w->orWhere('phone', 'like', "%{$digits}%")
                        ->orWhereIn('id', Line::where('msisdn', 'like', "%{$digits}%")->orWhere('iccid', 'like', "%{$digits}%")->select('customer_id'));
                }
            }))->orderByDesc('id');
    }

    /** New customer = a new account and its first line, in one form. */
    public function create(): View
    {
        return view('staff.customers.new', self::lineOptions() + ['customer' => new Customer]);
    }

    /**
     * The account exists only once its first line is activated (owner, Dec 4 2026). Everything is checked first; the
     * customer is held as pending while the carrier answers. Activated: the account becomes active (account number).
     * Refused, or stopped before the carrier: nothing is kept. No answer: kept pending with the line, to check.
     */
    public function store(Request $request, LineService $lines): RedirectResponse
    {
        $errors = [];
        try {
            $customerData = CustomerForm::fromRequest($request, true);
        } catch (ValidationException $e) {
            $errors = $e->errors();
        }
        try {
            $lineData = $this->lineFields($request);
        } catch (ValidationException $e) {
            $errors += $e->errors();
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        $customer = Customer::create(array_merge($customerData, ['pin' => $customerData['pin'] ?? CustomerForm::generatePin(),
            'status' => 'pending', 'created_by' => $this->by($request)]));
        $line = $this->activateLine($customer, $lineData, $request, $lines, $problem);

        if ($line === null || $line->status === 'failed') {
            $line?->delete();
            $customer->delete();

            return back()->withInput($request->except('pin'))->withErrors(['iccid' => $problem ?? $line?->attention ?? 'The line was not activated.']);
        }
        if (in_array($line->status, ['active', 'pending_payment'], true)) {
            $customer->update(['status' => 'active']);

            return redirect()->route('staff.lines.show', $line)->with($line->attention ? 'warn' : 'ok', "Line activated. Account {$customer->fresh()->account_number} created."
                .($line->status === 'pending_payment' ? ' The line waits for payment: '.($line->attention ?? 'press Top up when paid.') : '')
                .(CustomerForm::$uspsNote ? ' '.CustomerForm::$uspsNote : ''));
        }

        return redirect()->route('staff.lines.show', $line)->with('warn', ($line->attention ?? 'The line is not active yet.').' The account stays pending until it is.');
    }

    public function show(Customer $customer): View
    {
        return view('staff.customers.show', ['customer' => $customer->load(['lines.plan', 'lines.carrierPlan'])]);
    }

    public function edit(Customer $customer): View
    {
        return view('staff.customers.form', ['customer' => $customer]);
    }

    public function update(Request $request, Customer $customer): RedirectResponse
    {
        $customer->update(array_diff_key(CustomerForm::fromRequest($request, false), ['pin' => 1]));

        return redirect()->route('staff.customers.show', $customer)->with('ok', trim('Customer saved. '.CustomerForm::$uspsNote));
    }

    /** Show the account PIN to staff (to read to the customer): logged with the reason. */
    public function pin(Request $request, Customer $customer): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']]);
        SensitiveAccess::create(['subject_type' => 'customer', 'subject_ref' => $customer->account_number ?? 'customer-'.$customer->id, 'what' => 'account_pin',
            'by' => mb_substr($this->by($request), 0, 100), 'reason' => $data['reason'], 'source' => 'bss']);

        return back()->with('pin', $customer->pin);
    }

    public function activateForm(Customer $customer): View
    {
        return view('staff.customers.activate', self::lineOptions() + ['customer' => $customer]);
    }

    /** Another line on an existing account. */
    public function activate(Request $request, Customer $customer, LineService $lines): RedirectResponse
    {
        $line = $this->activateLine($customer, $this->lineFields($request), $request, $lines, $problem);
        if ($line === null) {
            return back()->withInput()->withErrors(['iccid' => $problem]);
        }
        if (in_array($line->status, ['active', 'pending_payment'], true) && $customer->status === 'pending') {
            $customer->update(['status' => 'active']);
        }

        return redirect()->route('staff.lines.show', $line)->with($line->status === 'active' && ! $line->attention ? 'ok' : 'warn',
            match ($line->status) { 'active' => 'Line activated.', 'pending_payment' => 'Line activated; it waits for payment'.($line->attention ? ': '.$line->attention : '.'), default => $line->attention ?? 'The line is not active.' });
    }

    /** @return array{carriers: mixed, plans: mixed} */
    private static function lineOptions(): array
    {
        return ['carriers' => Carrier::whereIn('status', ['live', 'sandbox'])->orderBy('name')->get(), 'plans' => LineController::plans()];
    }

    /** The line fields of the activation form, checked. */
    private function lineFields(Request $request): array
    {
        $digits = fn ($k) => preg_replace('/\D/', '', (string) $request->input($k));
        // The new-customer form has the holder's own ZIP as "zip" and the line's service ZIP as "line_zip".
        $in = ['carrier' => $request->input('carrier'), 'plan' => $request->input('plan'), 'iccid' => $digits('iccid'),
            'zip' => $request->has('line_zip') ? ($digits('line_zip') ?: $digits('zip')) : $digits('zip'), 'label' => $request->input('label'), 'imei' => $digits('imei') ?: null,
            'paid' => $request->boolean('paid')];
        $imeiAsk = (string) Settings::get('activation.imei');
        $data = Validator::make($in, [
            'carrier' => ['required', Rule::exists('carriers', 'code')],
            'plan' => ['required', Rule::exists('plans', 'id')],
            'iccid' => ['required', 'regex:/^\d{18,22}$/'],
            'zip' => ['required', 'regex:/^\d{5}$/'],
            'label' => ['nullable', 'string', 'max:100'],
            'paid' => ['boolean'],
            'imei' => $imeiAsk === 'off' ? ['nullable'] : [$imeiAsk === 'required' ? 'required' : 'nullable', 'regex:/^\d{14,16}$/'],
        ], ['iccid.regex' => 'Enter the SIM number (18 to 22 digits).', 'zip.regex' => 'Enter a 5-digit service ZIP code.',
            'imei.regex' => 'Enter the phone\'s IMEI (14 to 16 digits; dial *#06# on the phone).'])->validate();
        if ($imeiAsk === 'off') {
            $data['imei'] = null;
        }

        return $data;
    }

    /** Runs the activation; null with $problem when it stopped before a line was stored. */
    private function activateLine(Customer $customer, array $d, Request $request, LineService $lines, ?string &$problem): ?Line
    {
        $problem = null;
        $before = Line::max('id') ?? 0;
        try {
            return $lines->activate($customer, Carrier::where('code', $d['carrier'])->sole(), Plan::findOrFail($d['plan']), $d['iccid'],
                $d['zip'], $this->by($request), $d['label'] ?? null, $d['imei'] ?? null, (bool) ($d['paid'] ?? false));
        } catch (LineProblem $e) {
            $problem = $e->getMessage();

            return Line::where('customer_id', $customer->id)->where('id', '>', $before)->latest('id')->first();
        }
    }

    private function by(Request $request): string
    {
        return $request->user()->name.' <'.$request->user()->email.'>';
    }
}

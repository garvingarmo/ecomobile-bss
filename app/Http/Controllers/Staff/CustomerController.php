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
use Illuminate\Validation\Rule;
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

    public function create(): View
    {
        return view('staff.customers.form', ['customer' => new Customer]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = CustomerForm::fromRequest($request, true);
        $customer = Customer::create(array_merge($data, ['pin' => $data['pin'] ?? CustomerForm::generatePin(), 'created_by' => $this->by($request)]));

        return redirect()->route('staff.customers.activate', $customer)->with('ok', "Account {$customer->account_number} created. Now activate the line.");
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

        return redirect()->route('staff.customers.show', $customer)->with('ok', 'Customer saved.');
    }

    /** Show the account PIN to staff (to read to the customer): logged with the reason. */
    public function pin(Request $request, Customer $customer): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']]);
        SensitiveAccess::create(['subject_type' => 'customer', 'subject_ref' => $customer->account_number, 'what' => 'account_pin',
            'by' => mb_substr($this->by($request), 0, 100), 'reason' => $data['reason'], 'source' => 'bss']);

        return back()->with('pin', $customer->pin);
    }

    public function activateForm(Customer $customer): View
    {
        return view('staff.customers.activate', ['customer' => $customer,
            'carriers' => Carrier::whereIn('status', ['live', 'sandbox'])->orderBy('name')->get(), 'plans' => LineController::plans()]);
    }

    public function activate(Request $request, Customer $customer, LineService $lines): RedirectResponse
    {
        $request->merge(['iccid' => preg_replace('/\D/', '', (string) $request->input('iccid')), 'zip' => preg_replace('/\D/', '', (string) $request->input('zip')),
            'imei' => preg_replace('/\D/', '', (string) $request->input('imei')) ?: null]);
        $imeiAsk = (string) \App\Support\Settings::get('activation.imei');
        $data = $request->validate([
            'carrier' => ['required', Rule::exists('carriers', 'code')],
            'plan' => ['required', Rule::exists('plans', 'id')],
            'iccid' => ['required', 'regex:/^\d{18,22}$/'],
            'zip' => ['required', 'regex:/^\d{5}$/'],
            'label' => ['nullable', 'string', 'max:100'],
            'imei' => $imeiAsk === 'off' ? ['nullable'] : [$imeiAsk === 'required' ? 'required' : 'nullable', 'regex:/^\d{14,16}$/'],
        ], ['iccid.regex' => 'Enter the SIM number (18 to 22 digits).', 'zip.regex' => 'Enter a 5-digit ZIP code.',
            'imei.regex' => 'Enter the phone\'s IMEI (14 to 16 digits; dial *#06# on the phone).']);

        $before = Line::max('id') ?? 0;
        try {
            $line = $lines->activate($customer, Carrier::where('code', $data['carrier'])->sole(), Plan::findOrFail($data['plan']), $data['iccid'],
                $data['zip'], $this->by($request), $data['label'] ?? null, $imeiAsk === 'off' ? null : ($data['imei'] ?? null));
        } catch (LineProblem $e) {
            $line = Line::where('customer_id', $customer->id)->where('id', '>', $before)->latest('id')->first();
            if ($line === null) {
                return back()->withInput()->withErrors(['iccid' => $e->getMessage()]);
            }
        }

        return redirect()->route('staff.lines.show', $line)->with($line->status === 'active' ? 'ok' : 'warn',
            $line->status === 'active' ? 'Line activated.' : ($line->attention ?? 'The line is not active.'));
    }

    private function by(Request $request): string
    {
        return $request->user()->name.' <'.$request->user()->email.'>';
    }
}

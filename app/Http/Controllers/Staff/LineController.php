<?php

namespace App\Http\Controllers\Staff;

use App\Lines\LineProblem;
use App\Lines\LineService;
use App\Models\Line;
use App\Models\Plan;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** BSS lines (test lines first): view csr; activate, top up, suspend: admin. */
class LineController
{
    public function index(Request $request): View
    {
        $f = $request->validate(['status' => ['nullable', Rule::in(Line::STATUSES)], 'q' => ['nullable', 'string', 'max:30'],
            'attention' => ['nullable', 'boolean'], 'run' => ['nullable', Rule::in(['bss', 'telgoo5'])]]);
        $lines = Line::with(['customer', 'plan', 'carrier', 'carrierPlan', 'billingCode'])
            ->when($f['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($f['attention'] ?? null, fn ($q) => $q->whereNotNull('attention'))
            ->when($f['run'] ?? null, fn ($q, $r) => $q->where('managed_by', $r))   // run by the BSS or by Telgoo5
            ->when($f['q'] ?? null, fn ($q, $s) => $q->where(fn ($w) => $w->where('msisdn', 'like', '%'.preg_replace('/\D/', '', $s).'%')
                ->orWhere('iccid', 'like', '%'.preg_replace('/\D/', '', $s).'%')))
            ->orderByDesc('id')->paginate(50)->withQueryString();

        return view('staff.lines.index', ['lines' => $lines, 'f' => $f]);
    }

    /** Activate a line: find the customer first (or create one). */
    public function create(Request $request): View
    {
        $q = trim((string) ($request->validate(['q' => ['nullable', 'string', 'max:60']])['q'] ?? ''));

        return view('staff.lines.new', ['q' => $q, 'customers' => $q === '' ? collect() : CustomerController::search($q)->limit(20)->get()]);
    }

    /**
     * One place per line (owner, Dec 14 2026): a line with an account opens on the customer's Lines tab, where its plan,
     * expiry, actions and history are together. Only a line with no account keeps this page.
     */
    public function show(Line $line): View|RedirectResponse
    {
        if ($line->customer_id) {
            session()->reflash();   // a message for the line (e.g. after an activation) shows on the customer's page

            return redirect()->route('staff.customers.show', ['customer' => $line->customer_id, 'tab' => 'lines', 'line' => $line->id]);
        }

        return view('staff.lines.show', ['line' => $line->load(['customer', 'plan', 'carrier', 'carrierPlan', 'homeBillingCode', 'billingCode', 'events', 'portIn']),
            'plans' => self::plans($line->carrier_id)]);
    }

    public function topUp(Request $request, Line $line, LineService $lines): RedirectResponse
    {
        $data = $request->validate(['plan' => ['required', Rule::exists('plans', 'id')]]);

        $plan = Plan::findOrFail($data['plan']);

        return $this->run(function () use ($line, $plan, $lines, $request) {
            if ($line->byTelgoo5()) {   // before any money is taken into the BSS wallet
                throw new \App\Lines\LineProblem('This line is still run by Telgoo5: top it up through Telgoo5 (or switch it over to the BSS first).');
            }
            $price = app(\App\Billing\RenewalPrice::class)->forLine($line, $plan);
            $method = in_array($request->input('method'), ['cash', 'card', 'other'], true) ? $request->input('method') : 'other';
            if ($line->customer->wallet_cents < $price['total']) {   // take only what the wallet is short of
                app(\App\Billing\Wallet::class)->credit($line->customer, $price['total'] - $line->customer->wallet_cents, 'payment', $this->by($request), 'staff',
                    null, $line->id, $method, 'Top up '.$plan->code);
            }

            return $lines->topUpFromWallet($line, $plan, $this->by($request), 'staff');
        });
    }

    /** Customer's request (lost, stolen): hotline only. */
    public function suspend(Request $request, Line $line, LineService $lines): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', Rule::in(array_keys(LineService::HOTLINE_REASONS))]]);

        return $this->run(function () use ($line, $lines, $request, $data) {
            $lines->hotline($line, $this->by($request), $data['reason']);

            return 'Line suspended: hotline added. The plan and renewals continue.';
        });
    }

    /** Take over from the carrier: a line just moved from Telgoo5 gets its plan, code and dates from the carrier. */
    public function takeOver(Request $request, Line $line, LineService $lines): RedirectResponse
    {
        return $this->run(fn () => $lines->takeOverFromCarrier($line, $this->by($request)));
    }

    public function unsuspend(Request $request, Line $line, LineService $lines): RedirectResponse
    {
        return $this->run(function () use ($line, $lines, $request) {
            $lines->removeHotline($line, $this->by($request));

            return 'Suspension lifted: hotline removed.';
        });
    }

    /** Wi-Fi Calling: add / update (E911 address) / remove / check at the carrier. */
    public function wifiCalling(Request $request, Line $line, LineService $lines): RedirectResponse
    {
        $action = $request->validate(['action' => ['required', Rule::in(['add', 'update', 'remove', 'check'])]])['action'];
        $address = null;
        if (in_array($action, ['add', 'update'], true) && $request->filled('street1')) {
            $request->merge(['zip' => preg_replace('/\D/', '', (string) $request->input('zip')), 'state' => strtoupper((string) $request->input('state'))]);
            $a = $request->validate([
                'street1' => ['required', 'string', 'max:100'], 'street2' => ['nullable', 'string', 'max:100'],
                'city' => ['required', 'string', 'max:60'], 'state' => ['required', Rule::in(\App\Customers\CustomerForm::STATES)],
                'zip' => ['required', 'regex:/^\d{5}$/'],
            ], ['zip.regex' => 'Enter a 5-digit ZIP code.', 'state.in' => 'Choose a US state.']);
            $a = \App\Customers\CustomerForm::usps(array_map(fn ($v) => is_string($v) ? trim($v) : $v, $a), $request->boolean('address_as_entered'),
                ['address1' => 'street1', 'address2' => 'street2', 'city' => 'city', 'state' => 'state', 'zip' => 'zip']);
            $address = new \App\Suppliers\Address($a['street1'], ($a['street2'] ?? null) ?: null, $a['city'], $a['state'], $a['zip']);
        }
        if (in_array($action, ['add', 'update'], true) && $address === null) {   // owner, Dec 14 2026: always asked
            return back()->withErrors(['street1' => 'Enter the E911 address (where the customer is when calling 911 over Wi-Fi).']);
        }

        return $this->run(function () use ($action, $line, $lines, $request, $address) {
            $by = $this->by($request);

            return match ($action) {
                'add' => tap('Wi-Fi Calling added with the E911 address '.$address->oneLine().'.', fn () => $lines->addWifiCalling($line, $by, $address)),
                'update' => tap('E911 address updated to '.$address->oneLine().'.', fn () => $lines->updateE911($line, $by, $address)),
                'remove' => tap('Wi-Fi Calling removed.', fn () => $lines->removeWifiCalling($line, $by)),
                'check' => $lines->checkWifiCalling($line, $by),
            };
        });
    }

    /** Testing only: what the expiry check does to an unpaid line (carrier suspend plan). */
    public function suspendUnpaid(Request $request, Line $line, LineService $lines): RedirectResponse
    {
        return $this->run(function () use ($line, $lines, $request) {
            $lines->suspend($line, $this->by($request), 'non-payment, started by staff for a test');

            return 'Line suspended for non-payment (suspend plan).';
        });
    }

    /** The number, when the carrier did not send it at activation. */
    public function number(Request $request, Line $line): RedirectResponse
    {
        $request->merge(['msisdn' => preg_replace('/\D/', '', (string) $request->input('msisdn'))]);
        $data = $request->validate(['msisdn' => ['required', 'regex:/^1?\d{10}$/', Rule::unique('lines', 'msisdn')->ignore($line->id)]],
            ['msisdn.regex' => 'Enter the 10-digit phone number.']);
        $line->update(['msisdn' => substr($data['msisdn'], -10), 'attention' => null]);
        $line->events()->create(['event' => 'number_set', 'summary' => 'Number entered by staff: '.$line->number(), 'by' => $this->by($request)]);

        return back()->with('ok', 'Number saved.');
    }

    /** The eSIM QR (printable): logged with who and why; never cached by the browser. */
    public function esim(Request $request, Line $line, \App\Inventory\EsimQr $qr): \Illuminate\Http\Response|RedirectResponse
    {
        $reason = (string) $request->input('reason', '');
        try {
            $data = $qr->forLine($line, $this->by($request), $reason);
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['line' => $e->getMessage()]);
        }

        return response()->view('staff.lines.esim', ['line' => $line->load('customer'), 'qr' => $data])->header('Cache-Control', 'no-store, private');
    }

    /** Port-ins: open ones first (needs a fix on top), then the last finished ones. */
    public function portIns(Request $request): View
    {
        $status = (string) $request->query('status', 'open');
        $q = \App\Models\PortIn::with(['line.customer', 'carrier'])->orderByRaw("case when status = 'resolution_required' then 0 else 1 end")->latest('id');
        $q = match ($status) { 'open' => $q->whereIn('status', \App\Models\PortIn::OPEN), 'all' => $q, default => $q->where('status', $status) };

        return view('staff.lines.port-ins', ['ports' => $q->paginate(50)->withQueryString(), 'status' => $status,
            'counts' => \App\Models\PortIn::selectRaw('status, count(*) n')->groupBy('status')->pluck('n', 'status')]);
    }

    public function portCheck(Request $request, Line $line, LineService $lines): RedirectResponse
    {
        $port = $line->portIn ?? abort(404);

        return $this->run(fn () => 'Port-in: '.(\App\Models\PortIn::LABELS[$s = $lines->checkPort($port, $this->by($request))] ?? $s).'.');
    }

    /** Corrected details (staff, after "needs a fix"); account number and PIN only when they change. */
    public function portFix(Request $request, Line $line, LineService $lines): RedirectResponse
    {
        abort_unless($request->user()->hasRole('admin'), 403);
        $port = $line->portIn ?? abort(404);
        $p = CustomerController::portFields($request, true);

        return $this->run(function () use ($p, $port, $line, $lines, $request) {
            $d = CustomerController::completePort($p, $line->customer);
            $lines->fixPort($port, $d, $this->by($request));

            return 'Port-in details sent again.';
        });
    }

    public function portCancel(Request $request, Line $line, LineService $lines): RedirectResponse
    {
        abort_unless($request->user()->hasRole('admin'), 403);
        $port = $line->portIn ?? abort(404);
        $reason = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:200']])['reason'];

        return $this->run(function () use ($port, $lines, $request, $reason) {
            $lines->cancelPort($port, $this->by($request), 'cancelled by staff: '.$reason);

            return 'Port-in cancelled.';
        });
    }

    /** NetworkIP PIN: create / re-link it now. */
    public function ildEnsure(Request $request, Line $line, \App\Ild\IldService $ild): RedirectResponse
    {
        return back()->with('ok', 'International calling: '.$ild->ensure($line->load('carrier'), $this->by($request)).'.');
    }

    /** An international calling top-up (Unlimited, PayGo, Promo) on the line's PIN: paid, or free (payment skipped). */
    public function ildTopUp(Request $request, Line $line, \App\Ild\IldService $ild): RedirectResponse
    {
        $d = $request->validate(['addon' => ['required', 'string', 'max:40'], 'free' => ['required', 'in:0,1'], 'reason' => ['required', 'string', 'min:3', 'max:200']]);
        $addon = Plan::where('code', $d['addon'])->where('kind', 'addon')->where('status', 'active')->firstOrFail();
        $r = $ild->topUp($line->load('carrier'), $addon, $d['free'] === '1', $this->by($request).' ('.$d['reason'].')');

        return $r['ok'] ? back()->with('ok', $r['message']) : back()->withErrors(['line' => $r['message']]);
    }

    private function run(callable $fn): RedirectResponse
    {
        try {
            return back()->with('ok', $fn());
        } catch (LineProblem $e) {
            return back()->withErrors(['line' => $e->getMessage()]);
        }
    }

    /** Active plans with a carrier plan (on this carrier when given). */
    /** Plans for a change of plan on a line the BSS runs: linked to the line's carrier. */
    public static function plans(?int $carrierId = null)
    {
        return Plan::where('status', 'active')->orderBy('display_order')->orderBy('name')->get()
            ->filter(fn (Plan $p) => $p->activeMappings()->contains(fn ($m) => $carrierId === null || $m->carrier_id === $carrierId))->values();
    }

    /**
     * Plans on the BSS activation screens (owner, Dec 10 2026): the plans whose CSR channel is ticked. $via limits them
     * to how they are activated ('carrier' for the direct form on a customer's page).
     */
    public static function csrPlans(?string $via = null)
    {
        return Plan::where('status', 'active')->where('kind', 'plan')->orderBy('display_order')->orderBy('name')->get()
            ->filter(fn (Plan $p) => in_array('csr', (array) $p->channels, true) && ($via === null || $p->activatesVia() === $via))->values();
    }

    private function by(Request $request): string
    {
        return $request->user()->name.' <'.$request->user()->email.'>';
    }
}

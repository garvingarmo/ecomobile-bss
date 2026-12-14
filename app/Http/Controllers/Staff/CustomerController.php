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

            return back()->withInput($request->except('pin', 'port_pin'))->withErrors(['iccid' => $problem ?? $line?->attention ?? 'The line was not activated.']);
        }
        if ($line->status === 'porting') {
            return redirect()->route('staff.lines.show', $line)->with('ok', 'Port-in started for '.$line->number().'. The account is created when the old carrier releases the number (checked every 15 minutes).');
        }
        if (in_array($line->status, ['active', 'pending_payment'], true)) {
            $customer->update(['status' => 'active']);

            return redirect()->route('staff.lines.show', $line)->with($line->attention ? 'warn' : 'ok', "Line activated. Account {$customer->fresh()->account_number} created."
                .($line->status === 'pending_payment' ? ' The line waits for payment: '.($line->attention ?? 'press Top up when paid.') : '')
                .(CustomerForm::$uspsNote ? ' '.CustomerForm::$uspsNote : ''));
        }

        return redirect()->route('staff.lines.show', $line)->with('warn', ($line->attention ?? 'The line is not active yet.').' The account stays pending until it is.');
    }

    /**
     * The customer profile (owner, Dec 9 2026): tabs Overview, Lines, Billing, Notes, History, Access. Personal details,
     * line details, billing and notes are shown only once the caller is verified (App\Models\CallerVerification).
     */
    public function show(Request $request, Customer $customer, \App\Telgoo5\Bridge $bridge): View
    {
        $tab = in_array($request->query('tab'), self::TABS, true) ? $request->query('tab') : 'overview';
        $customer->load(['lines.plan', 'lines.carrierPlan', 'lines.carrier', 'lines.billingCode', 'lines.ildAccount', 'lines.portIn', 'contacts', 'addresses']);
        $verified = \App\Models\CallerVerification::current($customer, $request->user());
        // Lines run by Telgoo5 are refreshed from Telgoo5 on opening (Telgoo5 wins; at most every 2 minutes, up to 5 lines).
        // A line the BSS runs that also exists in Telgoo5 is only compared (App\Telgoo5\Mirror).
        $t5Down = null;
        if ($bridge->on()) {
            $stale = $customer->lines->filter(fn ($l) => $l->byTelgoo5() && ($l->t5_enrollment_id || $l->msisdn) && (! $l->t5_checked_at || $l->t5_checked_at->lt(now()->subMinutes(2))))->take(5);
            $until = microtime(true) + 15;   // a page never waits long on Telgoo5: what is not refreshed now is next time
            foreach ($stale as $l) {
                if (microtime(true) > $until) {
                    $t5Down = 'Telgoo5 is slow right now: some lines show what the BSS last had; they refresh next time.';
                    break;
                }
                try {
                    $d = $bridge->info($l->t5_enrollment_id ? ['enrollment_id' => $l->t5_enrollment_id] : ['mdn' => (string) $l->msisdn], 12, 5);
                    if ($d !== null) {
                        app(\App\Telgoo5\Mirror::class)->sync($d);
                    }
                } catch (\App\Telgoo5\Unavailable $e) {
                    $t5Down = $e->getMessage();
                    break;
                } catch (\Throwable $e) {
                    // what Telgoo5 sent did not fit the BSS copy: the profile still opens, with what the BSS has
                    report($e);
                    $t5Down = 'the refresh of '.$l->numberLabel().' failed ('.mb_substr($e->getMessage(), 0, 160).'); shown as last loaded';
                }
            }
            // Telgoo5's autopay on its lines in service (read only; at most every 10 minutes per line)
            if ($t5Down === null) {
                foreach ($customer->fresh()->lines->filter(fn ($l) => $l->byTelgoo5() && $l->t5_enrollment_id && in_array($l->status, ['active', 'suspended'], true)
                    && (empty($l->t5_data['autopay']['checked']) || \Illuminate\Support\Carbon::parse($l->t5_data['autopay']['checked'])->lt(now()->subMinutes(10))))->take(5) as $l) {
                    if (microtime(true) > $until) {
                        break;
                    }
                    try {
                        $a = $bridge->autopay($l->t5_enrollment_id);
                        $l->forceFill(['t5_data' => ['autopay' => $a] + (array) $l->t5_data])->saveQuietly();
                        $stale->push($l);
                    } catch (\App\Telgoo5\Unavailable) {
                        break;
                    }
                }
            }
            // the cards Telgoo5 keeps, on the Billing tab (masked; read again at most every minute: cards change outside the BSS)
            if ($tab === 'billing' && $t5Down === null && $verified && microtime(true) < $until) {
                $holder = \App\Payments\Telgoo5Cards::holderLine($customer);
                if ($holder && (empty($holder->t5_data['cards_checked']) || \Illuminate\Support\Carbon::parse($holder->t5_data['cards_checked'])->lt(now()->subMinute()))) {
                    try {
                        app(\App\Payments\Telgoo5Cards::class)->sync($customer);
                    } catch (\App\Telgoo5\Unavailable) {
                    }
                }
            }
            if ($stale->isNotEmpty()) {
                $customer->refresh()->load(['lines.plan', 'lines.carrierPlan', 'lines.carrier', 'lines.billingCode', 'lines.ildAccount', 'lines.portIn', 'contacts', 'addresses']);
            }
            if ($customer->lines->contains(fn ($l) => $l->byTelgoo5())) {
                $request->session()->put('t5_topup_ref', 'staff-'.\Illuminate\Support\Str::uuid());   // one form, one top-up
            }
        }
        $data = ['customer' => $customer, 't5Down' => $t5Down, 'tab' => $tab, 'verified' => $verified,
            'line' => $customer->lines->firstWhere('id', (int) $request->query('line')) ?? $customer->lines->first()];
        if ($verified) {
            $data['entries'] = $customer->walletEntries()->with('line')->limit($tab === 'billing' ? 100 : 25)->get();
            $data['notes'] = $customer->notes()->with('line')->get();
            if ($tab === 'history') {
                $data['history'] = self::history($customer);
            }
            if ($tab === 'access') {
                $data['access'] = self::access($customer);
            }
            if ($tab === 'lines' && $data['line']) {
                $data['netip'] = self::netip($data['line']);
            }
        }

        return view('staff.customers.show', $data);
    }

    public const TABS = ['overview', 'lines', 'billing', 'notes', 'history', 'access'];

    /**
     * International calling of a line run by Telgoo5 (Telgoo5 manages its NetworkIP account): read from NetworkIP by the
     * number (read-only, kept 10 minutes); the account ID found is kept with the line. Null when it does not apply.
     *
     * @return array{found: bool, account: ?string, status: ?string, message: string}|null
     */
    public static function netip(Line $line): ?array
    {
        $nip = app(\App\Ild\NetworkIp::class);
        if (! $line->byTelgoo5() || strlen((string) $line->msisdn) !== 10 || ! $nip->configured()
            || ! in_array($line->carrier?->code, (array) config('services.networkip.carriers', ['pwg']), true)) {
            return null;
        }
        $r = \Illuminate\Support\Facades\Cache::remember('netip:'.$line->msisdn, 600, fn () => $nip->lookup((string) $line->msisdn, 8));   // a page waits at most a few seconds
        $denied = in_array(($r['data']['faultCode'] ?? ''), \App\Ild\NetworkIp::NOT_ALLOWED, true);
        $connected = ! $denied && ($r['pin'] || (($r['data']['faultCode'] ?? '') !== '' && ! str_starts_with((string) $r['message'], 'HTTP')));
        if ($r['pin'] && ($line->t5_data['netip_account'] ?? null) !== $r['pin']) {
            $line->forceFill(['t5_data' => ['netip_account' => $r['pin']] + (array) $line->t5_data])->saveQuietly();
        }

        $status = $r['data']['accountStatus'] ?? ($r['data']['pinStatus'] ?? null);
        $bal = collect(['ILD $' => $r['data']['ildBalance'] ?? null, 'promo $' => $r['data']['promoBalance'] ?? null])->filter(fn ($v) => is_numeric($v))
            ->map(fn ($v, $k) => $k.number_format((float) $v, 2))->implode(', ');
        $unl = ($r['data']['unlimitedEnabled'] ?? '') === 'true' ? 'unlimited until '.($r['data']['unlimitedExpire'] ?? '?') : '';

        return ['found' => (bool) $r['pin'], 'account' => $r['pin'], 'status' => $status,
            'message' => $r['pin'] ? 'Account '.$r['pin'].($status ? ' · '.(['A' => 'active', 'I' => 'inactive', 'T' => 'terminated', 'S' => 'suspended'][$status] ?? $status) : '')
                .($unl ? ' · '.$unl : '').($bal ? ' · '.$bal : '')
                : ($denied ? 'Not readable: NetworkIP does not allow this login to look it up ('.$r['message'].')'
                    : ($connected ? 'No NetworkIP account on this number (NetworkIP: '.$r['message'].')' : 'NetworkIP did not answer ('.$r['message'].')'))];
    }

    /** Everything that happened on the account, newest first: line events, wallet movements, notes. */
    public static function history(Customer $customer): \Illuminate\Support\Collection
    {
        $ids = $customer->lines->pluck('id');
        $lineNo = $customer->lines->mapWithKeys(fn ($l) => [$l->id => $l->msisdn ? $l->number() : $l->iccid]);
        $events = \App\Models\LineEvent::whereIn('line_id', $ids)->latest('id')->limit(200)->get()
            ->map(fn ($e) => ['at' => $e->created_at, 'kind' => 'line', 'what' => \Illuminate\Support\Str::headline($e->event), 'text' => $e->summary, 'line' => $lineNo[$e->line_id] ?? null, 'by' => $e->by]);
        $wallet = $customer->walletEntries()->limit(100)->get()
            ->map(fn ($w) => ['at' => $w->created_at, 'kind' => 'wallet', 'what' => \App\Models\WalletEntry::TYPES[$w->type] ?? $w->type,
                'text' => ($w->kind === 'credit' ? '+' : '−').\App\Support\Fmt::money($w->amount_cents).' · balance '.\App\Support\Fmt::money($w->balance_cents).($w->note ? ' · '.$w->note : ''),
                'line' => $w->line_id ? ($lineNo[$w->line_id] ?? null) : null, 'by' => $w->by]);
        $notes = $customer->notes()->limit(100)->get()
            ->map(fn ($n) => ['at' => $n->created_at, 'kind' => 'note', 'what' => 'Note · '.(\App\Models\CustomerNote::TYPES[$n->type] ?? $n->type).($n->voided_at ? ' (voided)' : ''),
                'text' => \Illuminate\Support\Str::limit($n->body, 160), 'line' => $n->line_id ? ($lineNo[$n->line_id] ?? null) : null, 'by' => $n->by]);

        // receipts and notices sent to the customer (App\Notices\Notices): one line per channel, with what happened
        $notices = \App\Models\CustomerNotice::where('customer_id', $customer->id)->latest('id')->limit(100)->get()
            ->map(fn ($n) => ['at' => $n->created_at, 'kind' => 'notice', 'what' => 'Notice · '.(\App\Models\CustomerNotice::EVENTS[$n->event] ?? $n->event).' · '.strtoupper($n->channel),
                'text' => ['sent' => 'Sent', 'skipped' => 'Not sent', 'failed' => 'Failed', 'waiting' => 'Waiting'][$n->status].($n->to ? ' to '.$n->to : '').($n->reason ? ' · '.$n->reason : '').' · '.\Illuminate\Support\Str::limit(str_replace("\n", ' · ', $n->body), 140),
                'line' => $n->line_id ? ($lineNo[$n->line_id] ?? null) : null, 'by' => 'EcoMobile notices']);

        return $events->concat($wallet)->concat($notes)->concat($notices)->sortByDesc('at')->values()->take(300);
    }

    /** Who looked: caller verifications (and looks without one), PIN and eSIM reveals. */
    public static function access(Customer $customer): \Illuminate\Support\Collection
    {
        $refs = collect([$customer->account_number ?? 'customer-'.$customer->id]);
        foreach ($customer->lines as $l) {
            $refs->push('…'.substr((string) $l->iccid, -4));
            if ($l->msisdn) {
                $refs->push('…'.substr((string) $l->msisdn, -4));
            }
        }
        $looks = SensitiveAccess::whereIn('subject_ref', $refs->unique()->all())->latest('id')->limit(200)->get()
            ->map(fn ($a) => ['at' => $a->created_at, 'what' => \Illuminate\Support\Str::headline($a->what), 'detail' => $a->reason, 'by' => $a->by]);
        $checks = $customer->verifications()->with('user')->limit(200)->get()
            ->map(fn ($v) => ['at' => $v->created_at, 'what' => \App\Models\CallerVerification::METHODS[$v->method] ?? $v->method, 'detail' => $v->detail, 'by' => $v->user?->name ?? '–']);

        return $looks->concat($checks)->sortByDesc('at')->values();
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
            return back()->withInput($request->except('port_pin'))->withErrors(['iccid' => $problem]);
        }
        if ($line->status === 'porting') {
            return redirect()->route('staff.lines.show', $line)->with('ok', 'Port-in started for '.$line->number().'. The line activates when the old carrier releases the number.');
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
        return ['carriers' => Carrier::whereIn('status', ['live', 'sandbox'])->orderBy('name')->get(), 'plans' => LineController::csrPlans('carrier')];
    }

    /** The line fields of the activation form, checked. */
    private function lineFields(Request $request): array
    {
        $digits = fn ($k) => preg_replace('/\D/', '', (string) $request->input($k));
        // The new-customer form has the holder's own ZIP as "zip" and the line's service ZIP as "line_zip".
        $in = ['carrier' => $request->input('carrier'), 'plan' => $request->input('plan'), 'iccid' => $digits('iccid'),
            'zip' => $request->has('line_zip') ? ($digits('line_zip') ?: $digits('zip')) : $digits('zip'), 'label' => $request->input('label'), 'imei' => $digits('imei') ?: null,
            'paid' => \App\Orders\OrderService::paidMethod($request->input('paid')) !== null, 'paid_method' => \App\Orders\OrderService::paidMethod($request->input('paid'))];
        $imeiAsk = (string) Settings::get('activation.imei');
        $data = Validator::make($in, [
            'carrier' => ['required', Rule::exists('carriers', 'code')],
            'plan' => ['required', Rule::exists('plans', 'id')],
            'iccid' => ['required', 'regex:/^\d{18,22}$/'],
            'zip' => ['required', 'regex:/^\d{5}$/'],
            'label' => ['nullable', 'string', 'max:100'],
            'paid' => ['boolean'],
            'paid_method' => ['nullable', 'in:cash,card,other'],
            'imei' => $imeiAsk === 'off' ? ['nullable'] : [$imeiAsk === 'required' ? 'required' : 'nullable', 'regex:/^\d{14,16}$/'],
        ], ['iccid.regex' => 'Enter the SIM number (18 to 22 digits).', 'zip.regex' => 'Enter a 5-digit service ZIP code.',
            'imei.regex' => 'Enter the phone\'s IMEI (14 to 16 digits; dial *#06# on the phone).'])->validate();
        if ($imeiAsk === 'off') {
            $data['imei'] = null;
        }
        $data['port'] = self::portFields($request);

        return $data;
    }

    /**
     * "Bring the customer's number" (port-in), when its number is filled in. Name and billing address default to the
     * customer's (filled in by activateLine); they must match the old carrier's records, so they are not put in USPS form.
     */
    public static function portFields(Request $request, bool $fix = false): ?array
    {
        $digits = fn ($k) => preg_replace('/\D/', '', (string) $request->input($k));
        $msisdn = substr($digits('port_msisdn'), -10);
        if (! $fix && $msisdn === '') {
            return null;
        }
        $t = fn ($k) => trim((string) $request->input($k)) ?: null;
        $in = ['port_msisdn' => $msisdn, 'port_account' => $t('port_account'), 'port_pin' => $t('port_pin'), 'port_first_name' => $t('port_first_name'),
            'port_last_name' => $t('port_last_name'), 'port_street1' => $t('port_street1'), 'port_street2' => $t('port_street2'), 'port_city' => $t('port_city'),
            'port_state' => $t('port_state') ? strtoupper($t('port_state')) : null, 'port_zip' => $digits('port_zip') ?: null, 'port_authorized_by' => $t('port_authorized_by')];
        $name = ['nullable', 'string', 'max:60', 'regex:/^[A-Za-z][A-Za-z \'-]*$/'];
        $d = Validator::make($in, [
            'port_msisdn' => $fix ? ['nullable'] : ['required', 'regex:/^[2-9]\d{9}$/'],
            'port_account' => [$fix ? 'nullable' : 'required', 'string', 'max:30', 'regex:/^[A-Za-z0-9-]+$/'],
            'port_pin' => [$fix ? 'nullable' : 'required', 'string', 'max:20', 'regex:/^\S+$/'],
            'port_first_name' => $name, 'port_last_name' => $name,
            'port_street1' => ['nullable', 'string', 'max:100'], 'port_street2' => ['nullable', 'string', 'max:100'], 'port_city' => ['nullable', 'string', 'max:60'],
            'port_state' => ['nullable', Rule::in(CustomerForm::STATES)], 'port_zip' => ['nullable', 'regex:/^\d{5}$/'],
            'port_authorized_by' => ['nullable', 'string', 'max:120', 'regex:/^[A-Za-z][A-Za-z \'-]*$/'],
        ], ['port_msisdn.regex' => 'Enter the 10-digit number to bring.', 'port_account.regex' => 'Account number: letters and digits only.',
            'port_pin.regex' => 'The PIN has no spaces.', 'port_first_name.regex' => 'English letters only (the carrier refuses other characters).',
            'port_last_name.regex' => 'English letters only (the carrier refuses other characters).', 'port_authorized_by.regex' => 'English letters only.',
            'port_zip.regex' => 'Enter a 5-digit ZIP code.', 'port_state.in' => 'Choose a US state.'])->validate();

        return ['msisdn' => $d['port_msisdn'], 'account' => $d['port_account'], 'pin' => $d['port_pin'], 'first_name' => $d['port_first_name'] ?? null,
            'last_name' => $d['port_last_name'] ?? null, 'street1' => $d['port_street1'] ?? null, 'street2' => $d['port_street2'] ?? null,
            'city' => $d['port_city'] ?? null, 'state' => $d['port_state'] ?? null, 'zip' => $d['port_zip'] ?? null, 'authorized_by' => $d['port_authorized_by'] ?? null];
    }

    /** Port details with the customer's name and address where left empty. */
    public static function completePort(array $p, Customer $customer): array
    {
        $first = $p['first_name'] ?? $customer->first_name;
        $last = $p['last_name'] ?? $customer->last_name;
        $own = ($p['street1'] ?? null) !== null;
        $billing = new \App\Suppliers\Address((string) ($own ? $p['street1'] : $customer->address1), $own ? ($p['street2'] ?? null) : $customer->address2,
            (string) ($p['city'] ?? ($own ? '' : $customer->city)), (string) ($p['state'] ?? ($own ? '' : $customer->state)), (string) ($p['zip'] ?? ($own ? '' : $customer->zip)));
        if ($billing->street1 === '' || $billing->city === '' || $billing->state === '' || $billing->zip === '') {
            throw new LineProblem('Port-in: enter the billing address on the old account (street, city, state, ZIP).');
        }
        if (! preg_match('/^[A-Za-z][A-Za-z \'-]*$/', $first.' '.$last)) {
            throw new LineProblem('Port-in: the account holder\'s name must be English letters only; enter it under "Bring the customer\'s number".');
        }

        return ['msisdn' => $p['msisdn'] ?? null, 'account' => $p['account'] ?? null, 'pin' => $p['pin'] ?? null, 'first_name' => $first, 'last_name' => $last,
            'billing' => $billing, 'authorized_by' => $p['authorized_by'] ?? trim($first.' '.$last)];
    }

    /** Runs the activation; null with $problem when it stopped before a line was stored. */
    private function activateLine(Customer $customer, array $d, Request $request, LineService $lines, ?string &$problem): ?Line
    {
        $problem = null;
        $before = Line::max('id') ?? 0;
        $plan = Plan::findOrFail($d['plan']);
        $paidIn = 0;
        if (! empty($d['paid'])) {
            $paidIn = app(\App\Billing\Payments::class)->forNewLine($customer, $plan, \App\Models\ServiceZip::where('zip', $d['zip'])->value('state') ?? $customer->state,
                $this->by($request), 'staff', 'line-form:'.uniqid('', true), $d['paid_method'] ?? null);
        }
        try {
            $line = $lines->activate($customer, Carrier::where('code', $d['carrier'])->sole(), Plan::findOrFail($d['plan']), $d['iccid'],
                $d['zip'], $this->by($request), $d['label'] ?? null, $d['imei'] ?? null, (bool) ($d['paid'] ?? false),
                ($d['port'] ?? null) ? self::completePort($d['port'], $customer) : null);
        } catch (LineProblem $e) {
            $problem = $e->getMessage();
            $line = Line::where('customer_id', $customer->id)->where('id', '>', $before)->latest('id')->first();
        }
        if ($paidIn > 0 && ($line === null || $line->status === 'failed')) {
            app(\App\Billing\Payments::class)->returnUnused($customer, $line, $paidIn, $this->by($request), 'staff', 'Line not activated');
        }

        return $line;
    }

    private function by(Request $request): string
    {
        return $request->user()->name.' <'.$request->user()->email.'>';
    }
}

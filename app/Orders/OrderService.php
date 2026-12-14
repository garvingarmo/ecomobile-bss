<?php

namespace App\Orders;

use App\Customers\CustomerForm;
use App\Http\Controllers\Staff\CustomerController;
use App\Inventory\SimStatus;
use App\Lines\LineProblem;
use App\Lines\LineService;
use App\Models\Carrier;
use App\Models\Customer;
use App\Models\Line;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Plan;
use App\Models\Sim;
use App\Plans\PlanPricing;
use App\Support\Settings;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Activation orders, as the dealer portal runs them (docs/portal-activation-spec.md, owner Dec 8 2026): one customer,
 * 1–10 lines; every line checked before anything is created ("Nothing was activated or charged"); a SIM or number is
 * never in two orders (lock_key); then each line is activated in turn, one carrier call at a time, no pauses.
 */
final class OrderService
{
    public const MAX_LINES = 10;

    public const NOTHING = 'Nothing was activated or charged. Please fix the highlighted lines.';

    /** Seconds an order waits for the activation gate (tests set 0). */
    public static int $gateWait = 75;

    public function __construct(private readonly LineService $lines, private readonly PlanPricing $pricing) {}

    /**
     * The lines of the form, checked (no carrier calls). $state: the service state, for plan prices and availability.
     *
     * @return list<array{carrier: Carrier, plan: Plan, esim: bool, iccid: ?string, imei: ?string, port: ?array, wifi_calling: bool, retail: int}>
     */
    public function readLines(Request $request, ?string $state): array
    {
        $raw = array_values(array_filter((array) $request->input('lines', []), fn ($l) => is_array($l) && array_filter($l, fn ($v) => $v !== null && $v !== '' && ! is_array($v))));
        if ($raw === []) {
            throw ValidationException::withMessages(['lines' => 'Add at least one line.']);
        }
        if (count($raw) > self::MAX_LINES) {
            throw ValidationException::withMessages(['lines' => 'At most '.self::MAX_LINES.' lines in one order.']);
        }
        $imeiAsk = (string) Settings::get('activation.imei');
        $errors = [];
        $out = [];
        $seen = [];
        foreach ($raw as $i => $l) {
            $n = $i + 1;
            $digits = fn ($k) => preg_replace('/\D/', '', (string) ($l[$k] ?? ''));
            $in = ['carrier' => $l['carrier'] ?? null, 'plan' => $l['plan'] ?? null, 'esim' => ($l['esim'] ?? '0') === '1', 'iccid' => $digits('iccid'),
                'imei' => $digits('imei') ?: null, 'type' => ($l['type'] ?? 'new') === 'port' ? 'port' : 'new', 'wifi_calling' => ($l['wifi_calling'] ?? '1') !== '0'];
            $v = Validator::make($in, [
                'carrier' => ['required', Rule::exists('carriers', 'code')->whereIn('status', ['live', 'sandbox'])],
                'plan' => ['required', Rule::exists('plans', 'id')->where('status', 'active')->where('kind', 'plan')],
                'iccid' => $in['esim'] ? ['nullable'] : ['required', 'regex:/^\d{18,22}$/'],
                'imei' => [$in['esim'] || $imeiAsk === 'required' ? 'required' : 'nullable', 'nullable', 'regex:/^\d{14,16}$/'],
            ], ['iccid.required' => 'Enter the SIM number.', 'iccid.regex' => 'Enter the SIM number (18 to 22 digits).',
                'imei.required' => $in['esim'] ? 'An eSIM needs the phone\'s IMEI.' : 'Enter the phone\'s IMEI.', 'imei.regex' => 'Enter the phone\'s IMEI (14 to 16 digits; dial *#06#).',
                'carrier.required' => 'Choose the network.', 'carrier.exists' => 'Choose the network.', 'plan.required' => 'Choose a plan.', 'plan.exists' => 'Choose a plan.']);
            if ($v->fails()) {
                foreach ($v->errors()->messages() as $f => $m) {
                    $errors["lines.{$i}.{$f}"] = $m[0];
                }

                continue;
            }
            $carrier = Carrier::where('code', $in['carrier'])->sole();
            $plan = Plan::findOrFail($in['plan']);
            if ($state !== null && ! $plan->soldIn($state)) {
                $errors["lines.{$i}.plan"] = "This plan is not offered in {$state}.";

                continue;
            }
            if ($in['type'] === 'port' && ! $plan->allow_port_in) {
                $errors["lines.{$i}.plan"] = 'This plan is not sold for port-ins.';

                continue;
            }
            if ($in['type'] !== 'port' && ! $plan->allow_new) {
                $errors["lines.{$i}.plan"] = 'This plan is not sold for new numbers.';

                continue;
            }
            $port = null;
            if ($in['type'] === 'port') {
                try {
                    $port = CustomerController::portFields(self::portRequest($l));
                } catch (ValidationException $e) {
                    foreach ($e->errors() as $f => $m) {
                        $errors["lines.{$i}.port.".str_replace('port_', '', $f)] = $m[0];
                    }

                    continue;
                }
                $port['old_carrier'] = mb_substr(trim((string) ($l['port']['carrier'] ?? '')), 0, 60) ?: null;   // the old provider (Telgoo5 needs it)
                if (($l['port']['same'] ?? '1') === '1') {
                    foreach (['first_name', 'last_name', 'street1', 'street2', 'city', 'state', 'zip'] as $k) {
                        $port[$k] = null;   // the customer's own (filled in when the customer is known)
                    }
                }
            }
            $keys = array_filter([$in['iccid'] ?: null, $port ? 'port:'.$port['msisdn'] : null]);
            foreach ($keys as $k) {
                if (isset($seen[$k])) {
                    $errors["lines.{$i}.".(str_starts_with($k, 'port:') ? 'port.number' : 'iccid')] = 'Also on line '.$seen[$k].' of this order.';
                }
                $seen[$k] = $n;
            }
            $price = $this->pricing->current($plan, $state);
            $out[$i] = ['carrier' => $carrier, 'plan' => $plan, 'esim' => $in['esim'], 'iccid' => $in['iccid'] ?: null, 'imei' => $in['imei'],
                'port' => $port, 'wifi_calling' => $in['wifi_calling'], 'retail' => (int) ($price['price'] ?? 0)];
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return array_values($out);
    }

    /** The order: stored, every line checked first, then activated line by line. */
    /**
     * $async (API): once every line has passed its checks the order is kept as "queued" and answered at once; the lines
     * are activated right after (RunOrder, or the order watch as a safety net). $fields: channel, reference, dealer_ref.
     */
    public function submit(Request $request, string $by, ?Customer $addTo = null, bool $async = false, array $fields = []): Order
    {
        $errors = [];
        $customerData = null;
        if ($addTo === null) {
            try {
                $customerData = CustomerForm::fromRequest($request, true);
            } catch (ValidationException $e) {
                $errors = $e->errors();
            }
        }
        $state = $addTo?->state ?? ($customerData['state'] ?? null);
        try {
            $lines = $this->readLines($request, $state);
        } catch (ValidationException $e) {
            $errors += $e->errors();
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
        $zip = (string) ($addTo?->zip ?? $customerData['zip'] ?? '');
        if (! preg_match('/^\d{5}$/', $zip)) {
            throw ValidationException::withMessages(['zip' => 'The service ZIP code is needed for the lines.']);
        }
        // BSS screens say how the customer paid (owner, Dec 14 2026: cash, card at the store, other; "0" = not paid yet).
        $method = self::paidMethod($request->input('paid'));
        $paid = $method !== null || $request->boolean('paid', true);
        $t5 = app(\App\Telgoo5\Activation::class);
        foreach ($lines as $i => $l) {
            if ($l['plan']->activatesVia() === 'telgoo5' && ! $t5->routesPlan($l['carrier'], $l['plan'])) {
                throw ValidationException::withMessages(["lines.{$i}.plan" => 'This plan can\'t be activated on this network right now.']);
            }
        }
        $routed = array_values(array_unique(array_map(fn ($l) => $t5->routesPlan($l['carrier'], $l['plan']), $lines)));
        if (count($routed) > 1) {
            throw ValidationException::withMessages(['lines' => 'Lines of these networks can\'t be sent in one order right now. Please send them as separate orders.']);
        }
        $viaT5 = $routed === [true];
        if ($viaT5 && $addTo !== null && ! $addTo->t5_enrollment_id) {
            throw ValidationException::withMessages(['account' => 'Lines of this network can only be added to an account run by the current activation system.']);
        }

        // eSIM lines take the next free eSIM of their carrier (through Telgoo5: Telgoo5 assigns it).
        foreach ($lines as $i => $l) {
            if ($l['esim'] && ! $viaT5) {
                $taken = array_filter(array_column($lines, 'iccid'));
                $next = Sim::where('supplier', $l['carrier']->code)->where('type', 'esim')->where('status', SimStatus::InStock)
                    ->whereNotIn('iccid', $taken ?: [''])->orderBy('id')->value('iccid');
                if ($next === null) {
                    throw ValidationException::withMessages(["lines.{$i}.esim" => "No eSIM left in stock for {$l['carrier']->name}."]);
                }
                $lines[$i]['iccid'] = $next;
            }
        }

        $snapshot = $addTo
            ? ['first_name' => $addTo->first_name, 'last_name' => $addTo->last_name, 'account' => $addTo->account_number, 'zip' => $addTo->zip, 'state' => $addTo->state]
            : array_diff_key((array) $customerData, ['pin' => 1]);
        try {
            $order = DB::transaction(function () use ($lines, $addTo, $snapshot, $paid, $by, $fields) {
                $order = Order::create(['kind' => $addTo ? 'add' : 'new', 'status' => 'processing', 'customer_id' => $addTo?->id, 'customer' => $snapshot,
                    'line_count' => count($lines), 'retail_cents' => array_sum(array_column($lines, 'retail')), 'paid' => $paid, 'created_by' => mb_substr($by, 0, 150)] + $fields);
                foreach ($lines as $i => $l) {
                    $order->lines()->create(['line_no' => $i + 1, 'carrier_id' => $l['carrier']->id, 'plan_id' => $l['plan']->id, 'retail_cents' => $l['retail'],
                        'is_esim' => $l['esim'], 'iccid' => $l['iccid'], 'imei' => $l['imei'], 'is_port' => $l['port'] !== null, 'port_number' => $l['port']['msisdn'] ?? null,
                        'lock_key' => $l['port'] ? 'port:'.$l['port']['msisdn'] : $l['iccid'], 'wifi_calling' => $l['wifi_calling'], 'status' => 'pending']);
                }

                return $order;
            });
        } catch (QueryException $e) {
            if (str_contains(strtolower($e->getMessage()), 'unique')) {
                throw ValidationException::withMessages(['lines' => 'A SIM or number in this order is already being activated, or was activated before.']);
            }
            throw $e;
        }

        // One order at a time goes to the carriers (the portal's activation gate): from its first check until its last
        // line is answered. Waits up to 75 s; then nothing is sent.
        $gate = \Illuminate\Support\Facades\Cache::lock('activation-gate', 600);
        try {
            $gate->block(self::$gateWait);
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
            $order->delete();
            throw ValidationException::withMessages(['order' => 'Many activations are being sent right now. Nothing was activated or charged: please try again in a minute.']);
        }
        try {
            if ($viaT5) {
                $this->precheckTelgoo5($order, $lines, $zip, (string) $state, $addTo ? null : $customerData);
            } else {
                $this->precheck($order, $lines);
            }
            if ($async) {
                // Kept (encrypted, port PINs included) only until the lines are activated; then erased.
                $order->update(['status' => 'queued', 'message' => 'Checked; activating.', 'draft' => ['form' => $request->only(['lines', 'paid']),
                    'customer' => $customerData, 'zip' => $zip, 'add_to' => $addTo?->id, 'by' => $by]]);

                return $order->fresh(['lines.carrier', 'lines.plan']);
            }

            return $this->activateAll($order, $lines, $customerData, $addTo, $zip, $paid, $by, $method);
        } finally {
            $gate->release();
        }
    }

    /** A queued order (async): its lines are activated now, inside the gate. Safe to call twice. */
    public function runQueued(Order $order): Order
    {
        $id = $order->id;
        $gate = \Illuminate\Support\Facades\Cache::lock('activation-gate', 600);
        $gate->block(120);
        try {
            $order = Order::whereKey($id)->where('status', 'queued')->first();
            if ($order === null) {
                return Order::findOrFail($id);   // already run
            }
            $d = (array) $order->draft;
            $addTo = ! empty($d['add_to']) ? Customer::find($d['add_to']) : null;
            $request = new Request((array) ($d['form'] ?? []));
            $state = $addTo?->state ?? ($d['customer']['state'] ?? null);
            $lines = $this->readLines($request, $state);
            foreach ($order->lines as $ol) {   // eSIMs were chosen when the order was checked
                $lines[$ol->line_no - 1]['iccid'] = $ol->iccid;
            }
            $order->update(['status' => 'processing', 'draft' => null]);

            return $this->activateAll($order, $lines, $d['customer'] ?? null, $addTo, (string) $d['zip'], (bool) $order->paid, (string) ($d['by'] ?? 'order'),
                self::paidMethod($d['form']['paid'] ?? null));
        } finally {
            $gate->release();
        }
    }

    /** Through Telgoo5: every line checked in Telgoo5 first; nothing is created when one fails or Telgoo5 does not answer. */
    private function precheckTelgoo5(Order $order, array $lines, string $zip, string $state, ?array $customer): void
    {
        try {
            $problems = app(\App\Telgoo5\Activation::class)->check($lines, $zip, $state, $customer);
        } catch (\App\Telgoo5\Unavailable) {
            $order->delete();
            throw ValidationException::withMessages(['order' => 'The network did not answer the checks. Nothing was activated or charged: please try again in a minute.']);
        }
        if ($problems) {
            $order->delete();
            throw ValidationException::withMessages(['order' => self::NOTHING] + $problems);
        }
    }

    /** Every line checked before anything is created: nothing is activated when one fails. */
    private function precheck(Order $order, array $lines): void
    {
        $problems = [];
        foreach ($lines as $i => $l) {
            try {
                $this->lines->simCheck($l['carrier'], $l['iccid']);
                if ($l['port']) {
                    $this->lines->portCheck($l['carrier'], $l['port']['msisdn'], $l['iccid']);
                }
            } catch (LineProblem $e) {
                $problems["lines.{$i}.".($l['port'] && str_contains($e->getMessage(), 'port') ? 'port.number' : 'iccid')] = $e->getMessage();
            }
        }
        if ($problems) {
            $order->delete();
            throw ValidationException::withMessages(['order' => self::NOTHING] + $problems);
        }
    }

    /** The carrier part of an order, inside the gate: the customer, then each line in turn. */
    /** How a BSS screen says the customer paid: cash, card (at the store) or other; null when not said (or not paid). */
    public static function paidMethod(mixed $v): ?string
    {
        return in_array($v, ['cash', 'card', 'other'], true) ? $v : null;
    }

    private function activateAll(Order $order, array $lines, ?array $customerData, ?Customer $addTo, string $zip, bool $paid, string $by, ?string $method = null): Order
    {
        $t5 = app(\App\Telgoo5\Activation::class);
        if ($lines !== [] && $t5->routesPlan($lines[0]['carrier'], $lines[0]['plan'])) {
            return $t5->activate($order, $lines, $customerData, $addTo, $zip, $paid, $by);   // created through Telgoo5 (docs/telgoo5-bridge.md)
        }
        $customer = $addTo ?? Customer::create(array_merge((array) $customerData, ['pin' => $customerData['pin'] ?? CustomerForm::generatePin(),
            'status' => 'pending', 'created_by' => mb_substr($by, 0, 150), 'dealer_ref' => $order->dealer_ref]));
        $order->update(['customer_id' => $customer->id]);

        foreach ($order->lines as $ol) {
            $l = $lines[$ol->line_no - 1];
            $before = Line::max('id') ?? 0;
            $line = null;
            $problem = null;
            $paidIn = 0;
            if ($paid) {   // the order's payment for this line goes into the account wallet; its first period is taken when the plan starts
                $paidIn = app(\App\Billing\Payments::class)->forNewLine($customer, $l['plan'], ServiceZipState::of($zip) ?? $customer->state, $by,
                    (($order->channel ?? 'bss') === 'bss' ? 'staff' : $order->channel), 'order:'.$order->id.':'.$ol->line_no, $method);
                $ol->update(['retail_cents' => $paidIn]);
            }
            try {
                $port = $l['port'] ? CustomerController::completePort($l['port'], $customer) : null;
                $line = $this->lines->activate($customer, $l['carrier'], $l['plan'], (string) $ol->iccid, $zip, $by, 'order '.$order->label().' line '.$ol->line_no,
                    $ol->imei, $paid, $port, $ol->wifi_calling);
            } catch (LineProblem $e) {
                $problem = $e->getMessage();
                $line = Line::where('customer_id', $customer->id)->where('id', '>', $before)->latest('id')->first();
            }
            $this->recordLine($ol, $line, $problem);
            if ($paidIn > 0 && $ol->status === 'failed') {
                app(\App\Billing\Payments::class)->returnUnused($customer, $line, $paidIn, $by, (($order->channel ?? 'bss') === 'bss' ? 'staff' : $order->channel), 'Order '.$order->label().' line '.$ol->line_no.' not activated');
            }
        }

        $order->update(['retail_cents' => (int) $order->lines()->sum('retail_cents')]);
        $order->refreshStatus();
        $ok = $order->lines()->whereIn('status', ['active', 'waiting', 'port_pending'])->exists();
        if (! $addTo) {
            if ($ok && $order->lines()->whereIn('status', ['active', 'waiting'])->exists()) {
                $customer->update(['status' => 'active']);
            } elseif (! $ok) {
                Line::where('customer_id', $customer->id)->where('status', 'failed')->delete();
                if (! Line::where('customer_id', $customer->id)->exists()) {
                    $order->update(['customer_id' => null]);
                    $customer->delete();
                }
            }
        }

        return $order->fresh(['lines.carrier', 'lines.plan', 'lines.line']);
    }

    private function recordLine(OrderLine $ol, ?Line $line, ?string $problem): void
    {
        $status = match ($line?->status) {
            'active', 'hotlined' => 'active',
            'pending_payment' => 'waiting',
            'porting' => 'port_pending',
            'activating' => 'checking',
            default => 'failed',
        };
        $message = match ($status) {
            'active' => $line->attention ?: 'Activated.',
            'waiting' => $ol->order->paid ? 'Activated; the top-up has not gone through yet'.($line->attention ? ': '.$line->attention : '.').' The order keeps trying.'
                : 'Activated; waiting for payment (Top up on the line).',
            'port_pending' => 'Port submitted: the line activates when the number moves.',
            'checking' => 'No answer from the carrier: the SIM is held and checked every minute.',
            default => $problem ?? $line?->attention ?? 'Not activated.',
        };
        $watch = $status === 'checking' || ($status === 'waiting' && $ol->order->paid);
        $ol->update(['status' => $status, 'line_id' => $line?->exists ? $line->id : null, 'msisdn' => $line?->msisdn,
            'message' => mb_substr($message, 0, 255), 'lock_key' => $status === 'failed' ? null : $ol->lock_key,
            'next_check_at' => $watch ? now()->addMinute() : null]);
    }

    /** The port part of one order line as the request portFields() reads. */
    private static function portRequest(array $l): Request
    {
        $p = (array) ($l['port'] ?? []);

        return new Request(['port_msisdn' => $p['number'] ?? '', 'port_account' => $p['account'] ?? '', 'port_pin' => $p['pin'] ?? '',
            'port_first_name' => $p['first_name'] ?? '', 'port_last_name' => $p['last_name'] ?? '', 'port_street1' => $p['street1'] ?? '',
            'port_street2' => $p['street2'] ?? '', 'port_city' => $p['city'] ?? '', 'port_state' => $p['state'] ?? '', 'port_zip' => $p['zip'] ?? '',
            'port_authorized_by' => $p['authorized_by'] ?? '']);
    }

    /** An Active account by its number (MDN) or account number, for Add a line. */
    public static function findAccount(string $q): ?Customer
    {
        $q = trim($q);
        $digits = preg_replace('/\D/', '', $q);
        if (strlen($digits) < 10 && ($acct = Customer::accountQuery($q)) !== null) {
            return Customer::where('account_number', $acct)->where('status', 'active')->first();
        }
        if (strlen($digits) >= 10) {
            $line = Line::where('msisdn', substr($digits, -10))->whereIn('status', ['active', 'hotlined', 'pending_payment', 'suspended'])->first();

            return $line?->customer?->status === 'active' ? $line->customer : null;
        }

        return null;
    }
}

/** The state of a service ZIP (service area), when known. */
final class ServiceZipState
{
    public static function of(string $zip): ?string
    {
        return \App\Models\ServiceZip::where('zip', $zip)->value('state');
    }
}

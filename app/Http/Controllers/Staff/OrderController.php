<?php

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Staff\LineController;
use App\Lines\LineProblem;
use App\Lines\LineService;
use App\Models\Carrier;
use App\Models\Customer;
use App\Models\Order;
use App\Orders\OrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * New activation and Add a line, as in the dealer portal (docs/portal-activation-spec.md): one customer, 1–10 lines,
 * each with its own network, plan, SIM or eSIM, new number or port, and Wi-Fi Calling.
 */
class OrderController
{
    public function create(Request $request): View
    {
        $draft = $this->resume($request, 'new');

        return view('staff.orders.new', self::options() + ['customer' => null, 'mode' => 'new', 'draft' => $draft]);
    }

    /** ?resume=<saved order>: its form comes back (never port PINs). */
    private function resume(Request $request, string $kind): ?Order
    {
        if (! $request->filled('resume')) {
            return null;
        }
        $draft = Order::where('id', (int) $request->query('resume'))->where('status', 'saved')->where('kind', $kind)->first();
        if ($draft && ! $request->session()->hasOldInput()) {
            $request->session()->flashInput((array) $draft->draft);
        }

        return $draft;
    }

    /** Add a line: find an Active account by its number or account number first. */
    public function addLine(Request $request): View
    {
        $q = trim((string) $request->query('q', ''));
        $draft = $this->resume($request, 'add');
        $customerId = $request->query('customer') ?? $draft?->customer_id;
        $customer = $customerId ? Customer::where('id', (int) $customerId)->where('status', 'active')->first()
            : ($q !== '' ? OrderService::findAccount($q) : null);

        return view('staff.orders.new', self::options() + ['customer' => $customer, 'mode' => 'add', 'q' => $q, 'draft' => $draft]);
    }

    public function store(Request $request, OrderService $orders): RedirectResponse
    {
        return $this->submit($request, $orders, null);
    }

    public function storeAdd(Request $request, Customer $customer, OrderService $orders): RedirectResponse
    {
        abort_unless($customer->status === 'active', 404);

        return $this->submit($request, $orders, $customer);
    }

    private function submit(Request $request, OrderService $orders, ?Customer $customer): RedirectResponse
    {
        if ($request->input('action') === 'save') {
            return $this->saveDraft($request, $customer);
        }
        try {
            $order = $orders->submit($request, $request->user()->name.' <'.$request->user()->email.'>', $customer);
        } catch (ValidationException $e) {
            return back()->withInput(self::withoutPins($request))->withErrors($e->errors());
        }

        if ($request->filled('resume')) {
            Order::where('id', (int) $request->input('resume'))->where('status', 'saved')->delete();   // the saved order became this order
        }

        return redirect()->route('staff.orders.show', $order)->with($order->status === 'done' ? 'ok' : 'warn', $order->message);
    }

    /** Save order: the form as it is (no checks, nothing sent), port PINs left out. */
    private function saveDraft(Request $request, ?Customer $customer): RedirectResponse
    {
        $data = self::withoutPins($request);
        unset($data['_token'], $data['action'], $data['resume']);
        $lines = array_values(array_filter((array) ($data['lines'] ?? []), 'is_array'));
        $retail = collect($lines)->sum(fn ($l) => (int) (app(\App\Plans\PlanPricing::class)->current(\App\Models\Plan::find((int) ($l['plan'] ?? 0)) ?? new \App\Models\Plan)['price'] ?? 0));
        $fields = ['kind' => $customer ? 'add' : 'new', 'status' => 'saved', 'customer_id' => $customer?->id,
            'customer' => $customer ? ['first_name' => $customer->first_name, 'last_name' => $customer->last_name, 'account' => $customer->account_number]
                : ['first_name' => $data['first_name'] ?? null, 'last_name' => $data['last_name'] ?? null],
            'line_count' => max(1, min(10, count($lines))), 'retail_cents' => $retail, 'paid' => ($data['paid'] ?? '1') === '1' || \App\Orders\OrderService::paidMethod($data['paid'] ?? null) !== null, 'draft' => $data,
            'created_by' => mb_substr($request->user()->name.' <'.$request->user()->email.'>', 0, 150)];
        $draft = $request->filled('resume') ? Order::where('id', (int) $request->input('resume'))->where('status', 'saved')->first() : null;
        $draft ? $draft->update($fields) : $draft = Order::create($fields);

        return redirect()->route('staff.orders.queue')->with('ok', "Saved as order Q-{$draft->id}. Open it any time from the Order queue. Port PINs are not saved: enter them again.");
    }

    public function cancelDraft(Order $order): RedirectResponse
    {
        abort_unless($order->status === 'saved', 404);
        $order->update(['status' => 'cancelled']);

        return back()->with('ok', "Order Q-{$order->id} cancelled. Nothing was activated or charged.");
    }

    /** The Order queue (as in the dealer portal): every order, saved, in progress, done and cancelled. */
    public function queue(Request $request): View
    {
        $status = (string) $request->query('status', 'all');
        $days = in_array((int) $request->query('days'), [7, 30, 90, 365], true) ? (int) $request->query('days') : 30;
        $q = trim((string) $request->query('q', ''));
        $base = Order::where('created_at', '>=', now()->subDays($days));
        if ($q !== '') {
            $digits = preg_replace('/\D/', '', $q);
            $base->where(function ($w) use ($q, $digits) {
                if ($digits !== '') {
                    $w->orWhere('id', (int) $digits)->orWhereHas('lines', fn ($l) => $l->where('iccid', 'like', "%{$digits}%")
                        ->orWhere('msisdn', 'like', "%{$digits}%")->orWhere('port_number', 'like', "%{$digits}%"));
                }
                $w->orWhereHas('customerRecord', fn ($c) => $c->where('account_number', strtoupper($q))->orWhere('first_name', 'like', "%{$q}%")->orWhere('last_name', 'like', "%{$q}%"))
                    ->orWhere('customer', 'like', '%'.str_replace(['%', '_'], '', $q).'%');
            });
        }
        $counts = (clone $base)->selectRaw('status, count(*) n')->groupBy('status')->pluck('n', 'status');
        $orders = (clone $base)->when($status !== 'all', fn ($w) => $w->where('status', $status))
            ->with(['lines', 'customerRecord'])->latest('id')->paginate(50)->withQueryString();

        return view('staff.orders.queue', ['orders' => $orders, 'counts' => $counts, 'status' => $status, 'days' => $days, 'q' => $q]);
    }

    /** Release SIM hold (staff): one last check of a line with no answer; activated → kept; otherwise not activated, SIM freed. */
    public function releaseLine(Request $request, Order $order, \App\Models\OrderLine $orderLine, LineService $lines): RedirectResponse
    {
        abort_unless($orderLine->order_id === $order->id && $orderLine->status === 'checking' && $orderLine->line, 404);
        $by = $request->user()->name.' <'.$request->user()->email.'>';
        try {
            $found = $lines->recheckActivation($orderLine->line, $by);
        } catch (LineProblem $e) {
            return back()->withErrors(['line' => $e->getMessage()]);
        }
        if ($found === 'activated') {
            app(\App\Orders\OrderWatch::class)->check($orderLine->fresh(), $by);

            return back()->with('ok', "Line {$orderLine->line_no} was activated at the carrier: kept.");
        }
        if ($found === 'unknown') {
            return back()->withErrors(['line' => 'The carrier did not answer the SIM check: try again in a moment.']);
        }
        $lines->abandonActivation($orderLine->line, $by, 'SIM hold released by staff: not activated at the carrier.');
        $orderLine->update(['status' => 'failed', 'lock_key' => null, 'next_check_at' => null, 'message' => 'Not activated (SIM hold released by staff). Not charged; the SIM can be used again.']);
        $order->refreshStatus();

        return back()->with('ok', "Line {$orderLine->line_no}: SIM hold released.");
    }

    public function show(Order $order): View|RedirectResponse
    {
        if (in_array($order->status, ['saved', 'cancelled'], true) && $order->draft) {
            return redirect()->route('staff.orders.queue', ['status' => $order->status]);
        }
        return view('staff.orders.show', ['order' => $order->load(['lines.carrier', 'lines.plan', 'lines.line', 'customerRecord'])]);
    }

    /** "Check now" on a line that is checking or waiting. */
    public function checkLine(Request $request, Order $order, \App\Models\OrderLine $orderLine, \App\Orders\OrderWatch $watch): RedirectResponse
    {
        abort_unless($orderLine->order_id === $order->id, 404);
        if (! in_array($orderLine->status, ['checking', 'waiting'], true)) {
            return back()->with('ok', 'This line is '.(\App\Models\OrderLine::LABELS[$orderLine->status] ?? $orderLine->status).'.');
        }
        try {
            $r = $watch->check($orderLine, $request->user()->name.' <'.$request->user()->email.'>');
        } catch (LineProblem $e) {
            return back()->withErrors(['line' => $e->getMessage()]);
        }

        return back()->with($r === 'activated' ? 'ok' : 'warn', 'Line '.$orderLine->line_no.': '.$orderLine->fresh()->message);
    }

    /** Live check of one SIM or port number (Check buttons). Read-only. */
    public function check(Request $request, LineService $lines): JsonResponse
    {
        $d = $request->validate(['what' => ['required', 'in:sim,port'], 'carrier' => ['required', 'exists:carriers,code'],
            'iccid' => ['required_if:what,sim', 'nullable', 'string', 'max:30'], 'number' => ['required_if:what,port', 'nullable', 'string', 'max:20']]);
        $carrier = Carrier::where('code', $d['carrier'])->sole();
        $iccid = preg_replace('/\D/', '', (string) ($d['iccid'] ?? ''));
        try {
            $note = $d['what'] === 'sim'
                ? 'SIM '.$lines->simCheck($carrier, $iccid)
                : 'Number '.$lines->portCheck($carrier, substr(preg_replace('/\D/', '', (string) $d['number']), -10), $iccid ?: '0');
        } catch (LineProblem $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()]);
        }

        return response()->json(['ok' => true, 'message' => ucfirst($note).'.']);
    }

    /** Port PINs are never kept, not even in the form after an error. */
    private static function withoutPins(Request $request): array
    {
        $in = $request->except('pin');
        foreach ((array) ($in['lines'] ?? []) as $i => $l) {
            if (is_array($l) && isset($l['port']['pin'])) {
                $in['lines'][$i]['port']['pin'] = '';
            }
        }

        return $in;
    }

    private static function options(): array
    {
        return ['carriers' => Carrier::whereIn('status', ['live', 'sandbox'])->orderBy('name')->get(), 'plans' => $plans = LineController::csrPlans(),
            'prices' => $plans->mapWithKeys(fn ($p) => [$p->id => (int) (app(\App\Plans\PlanPricing::class)->current($p)['price'] ?? 0)])];
    }
}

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
    public function create(): View
    {
        return view('staff.orders.new', self::options() + ['customer' => null, 'mode' => 'new']);
    }

    /** Add a line: find an Active account by its number or account number first. */
    public function addLine(Request $request): View
    {
        $q = trim((string) $request->query('q', ''));
        $customer = $request->filled('customer') ? Customer::where('id', (int) $request->query('customer'))->where('status', 'active')->first()
            : ($q !== '' ? OrderService::findAccount($q) : null);

        return view('staff.orders.new', self::options() + ['customer' => $customer, 'mode' => 'add', 'q' => $q]);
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
        try {
            $order = $orders->submit($request, $request->user()->name.' <'.$request->user()->email.'>', $customer);
        } catch (ValidationException $e) {
            return back()->withInput(self::withoutPins($request))->withErrors($e->errors());
        }

        return redirect()->route('staff.orders.show', $order)->with($order->status === 'done' ? 'ok' : 'warn', $order->message);
    }

    public function show(Order $order): View
    {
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
        return ['carriers' => Carrier::whereIn('status', ['live', 'sandbox'])->orderBy('name')->get(), 'plans' => LineController::plans(),
            'prices' => LineController::plans()->mapWithKeys(fn ($p) => [$p->id => (int) (app(\App\Plans\PlanPricing::class)->current($p)['price'] ?? 0)])];
    }
}

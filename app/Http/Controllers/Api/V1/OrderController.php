<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\Idempotent;
use App\Api\Neutral;
use App\Customers\CustomerForm;
use App\Models\Customer;
use App\Models\Order;
use App\Orders\OrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Orders from the dealer portal (docs/api-v1.md): the same engine as the staff New activation / Add a line (every line
 * checked first; one order at a time; order watch). The portal keeps dealer money; the BSS keeps customers and lines.
 */
class OrderController
{
    public function store(Request $request, OrderService $orders): JsonResponse
    {
        $channel = $request->attributes->get('channel');
        $reference = trim((string) $request->input('reference'));
        if (! preg_match('/^[A-Za-z0-9._:-]{1,64}$/', $reference)) {
            return Neutral::error('invalid', 'Send your own order reference (1-64 letters, digits, . _ : -).', ['reference' => 'Required.']);
        }

        return Idempotent::run($channel, 'order', $reference, function () use ($request, $orders, $channel, $reference) {
            $addTo = null;
            if ($request->filled('account')) {
                $addTo = Customer::where('account_number', strtoupper((string) $request->input('account')))->where('status', 'active')->first();
                if ($addTo === null) {
                    return Neutral::error('invalid', 'No active account with this account number.', ['account' => 'Not found or not active.']);
                }
            }
            $form = $this->form($request, $addTo !== null);
            if ($form instanceof JsonResponse) {
                return $form;
            }
            CustomerForm::$contactOptional = true;
            try {
                $order = $orders->submit($form, $channel->name.' (API)', $addTo);
            } catch (ValidationException $e) {
                CustomerForm::$contactOptional = false;
                $errors = $e->errors();
                $message = $errors['order'][0] ?? $errors['lines'][0] ?? 'Please fix the highlighted fields. Nothing was activated or charged.';
                unset($errors['order']);

                return Neutral::error('refused', $message, $errors);
            }
            CustomerForm::$contactOptional = false;
            $order->update(['channel' => $channel->code, 'reference' => $reference, 'dealer_ref' => mb_substr((string) $request->input('dealer'), 0, 40) ?: null]);
            if ($order->customerRecord && ! $addTo && $request->filled('dealer')) {   // the selling dealer and store, for commissions
                $order->customerRecord->update(['dealer_ref' => mb_substr((string) $request->input('dealer'), 0, 40), 'store_ref' => mb_substr((string) $request->input('store'), 0, 40) ?: null]);
            }

            return response()->json(['order' => Neutral::order($order->fresh())], 201);
        });
    }

    public function show(Request $request, Order $order): JsonResponse
    {
        if ($order->channel !== $request->attributes->get('channel')->code || $order->status === 'saved') {
            return Neutral::error('not_found', 'No such order.', [], 404);
        }

        return response()->json(['order' => Neutral::order($order)]);
    }

    /** By the caller's own reference. */
    public function byReference(Request $request): JsonResponse
    {
        $order = Order::where('channel', $request->attributes->get('channel')->code)->where('reference', (string) $request->query('reference'))->first();

        return $order ? response()->json(['order' => Neutral::order($order)]) : Neutral::error('not_found', 'No such order.', [], 404);
    }

    /** The JSON order as the order form: network → the carrier that takes it, plan code → plan. */
    private function form(Request $request, bool $add): Request|JsonResponse
    {
        $lines = [];
        $errors = [];
        foreach (array_values((array) $request->input('lines', [])) as $i => $l) {
            $l = (array) $l;
            $carrier = Neutral::carrierFor((string) ($l['network'] ?? ''));
            $plan = Neutral::plan((string) ($l['plan'] ?? ''));
            if ($carrier === null) {
                $errors["lines.{$i}.network"] = 'Unknown network, or not taking activations now.';
            }
            if ($plan === null) {
                $errors["lines.{$i}.plan"] = 'Unknown plan code.';
            }
            $port = (array) ($l['port'] ?? []);
            $lines[] = ['carrier' => $carrier?->code, 'plan' => $plan?->id, 'esim' => ! empty($l['esim']) ? '1' : '0', 'iccid' => (string) ($l['iccid'] ?? ''),
                'imei' => (string) ($l['imei'] ?? ''), 'type' => ($l['type'] ?? 'new') === 'port' ? 'port' : 'new',
                'wifi_calling' => array_key_exists('wifi_calling', $l) && ! $l['wifi_calling'] ? '0' : '1',
                'port' => $port ? ['number' => (string) ($port['number'] ?? ''), 'account' => (string) ($port['account'] ?? ''), 'pin' => (string) ($port['pin'] ?? ''),
                    'same' => array_key_exists('same_as_customer', $port) && ! $port['same_as_customer'] ? '0' : '1',
                    'first_name' => $port['first_name'] ?? '', 'last_name' => $port['last_name'] ?? '', 'street1' => $port['address1'] ?? '',
                    'street2' => $port['address2'] ?? '', 'city' => $port['city'] ?? '', 'state' => $port['state'] ?? '', 'zip' => $port['zip'] ?? '',
                    'authorized_by' => $port['authorized_by'] ?? ''] : []];
        }
        if ($lines === []) {
            $errors['lines'] = 'Send at least one line.';
        }
        if ($errors) {
            return Neutral::error('invalid', 'Please fix the highlighted fields. Nothing was activated or charged.', $errors);
        }
        $c = (array) $request->input('customer', []);
        $data = ['lines' => $lines, 'paid' => $request->boolean('paid', true) ? '1' : '0'];
        if (! $add) {
            $data += ['first_name' => $c['first_name'] ?? null, 'last_name' => $c['last_name'] ?? null, 'email' => $c['email'] ?? null,
                'phone' => $c['phone'] ?? null, 'address1' => $c['address1'] ?? null, 'address2' => $c['address2'] ?? null, 'city' => $c['city'] ?? null,
                'state' => $c['state'] ?? null, 'zip' => $c['zip'] ?? null, 'pin' => $c['pin'] ?? null,
                'address_as_entered' => ! empty($c['address_as_entered']) ? '1' : null];
        }

        return new Request($data);
    }
}

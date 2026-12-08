<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\Idempotent;
use App\Api\Neutral;
use App\Lines\LineProblem;
use App\Lines\LineService;
use App\Models\Line;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** A BSS line by its number: look-up, and top-up (renew, change plan, or restore after non-payment). */
class LineController
{
    public function show(string $number): JsonResponse
    {
        $line = self::find($number);

        return $line ? response()->json(['line' => Neutral::line($line)]) : Neutral::error('not_found', 'No BSS line with this number.', [], 404);
    }

    /**
     * Top-up (paid by the caller): the same plan renews; another plan changes the plan from today; a suspended line comes
     * back; a line waiting for payment starts its plan. Body: reference (own, unique), plan (code).
     */
    public function topUp(Request $request, string $number, LineService $lines): JsonResponse
    {
        $reference = trim((string) $request->input('reference'));
        if (! preg_match('/^[A-Za-z0-9._:-]{1,64}$/', $reference)) {
            return Neutral::error('invalid', 'Send your own top-up reference (1-64 letters, digits, . _ : -).', ['reference' => 'Required.']);
        }

        return Idempotent::run($request->attributes->get('channel'), 'top_up', $reference, function () use ($request, $number, $lines, $reference) {
            $channel = $request->attributes->get('channel');
            $line = self::find($number);
            if ($line === null || ! $line->customer) {
                return Neutral::error('not_found', 'No BSS line with this number.', [], 404);
            }
            $amount = $request->input('amount_cents');
            if ($amount !== null && (! is_numeric($amount) || (int) $amount < 1 || (int) $amount > 500000)) {
                return Neutral::error('invalid', 'amount_cents: a whole number of cents, 1 to 500000.', ['amount_cents' => 'Invalid.']);
            }
            $plan = $request->filled('plan') ? Neutral::plan((string) $request->input('plan')) : null;
            if ($request->filled('plan') && $plan === null) {
                return Neutral::error('invalid', 'Unknown plan code.', ['plan' => 'Unknown.']);
            }
            if ($amount === null && $plan === null) {
                return Neutral::error('invalid', 'Send amount_cents (money into the account wallet) and / or plan (apply that plan now).', ['amount_cents' => 'Required without plan.']);
            }
            if (! in_array($line->status, ['pending_payment', 'active', 'hotlined', 'suspended'], true)) {
                return Neutral::error('invalid', 'This line cannot be topped up now (it is '.str_replace('_', ' ', $line->status).').', ['number' => 'Not topped up.']);
            }
            $by = $channel->name.' (API)';
            $wallet = app(\App\Billing\Wallet::class);
            $customer = $line->customer;
            $applyPlan = $plan ?? $line->plan;
            $price = app(\App\Billing\RenewalPrice::class)->forLine($line, $applyPlan);
            // The money goes into the account wallet. With a plan and no amount: the plan's price was paid.
            $in = $amount !== null ? (int) $amount : max(0, $price['total'] - $wallet->balance($customer));
            if ($in > 0) {
                $wallet->credit($customer, $in, 'payment', $by, $channel->code, 'api:'.$reference, $line->id, 'portal', 'Top-up '.($plan ? $plan->code : ''));
            }
            // Applied now: a plan asked for, or a line that is waiting or suspended (it comes back as soon as the wallet holds the price).
            // An active line with money only renews by itself at its renewal date, from the wallet.
            $apply = $plan !== null || in_array($line->status, ['pending_payment', 'suspended'], true);
            $message = 'Added to the account wallet.';
            if ($apply) {
                if ($wallet->balance($customer) < $price['total']) {
                    $message = 'Added to the account wallet; not enough yet for '.$applyPlan->code.' ($'.number_format($price['total'] / 100, 2).').';
                } else {
                    try {
                        $message = $lines->topUpFromWallet($line, $applyPlan, $by, $channel->code);
                    } catch (LineProblem $e) {
                        return response()->json(['ok' => false, 'applied' => false, 'message' => Neutral::text($e->getMessage().' The money stays in the account wallet.'),
                            'wallet_cents' => $wallet->balance($customer), 'line' => Neutral::line($line->fresh())], 502);
                    }
                }
            }

            return response()->json(['ok' => true, 'applied' => $apply && ! str_starts_with($message, 'Added'), 'message' => Neutral::text($message),
                'wallet_cents' => $wallet->balance($customer), 'line' => Neutral::line($line->fresh())]);
        });
    }

    /** The eSIM's QR data (activation code) for the dealer to show the customer. Logged with who and why, like staff looks. */
    public function esim(Request $request, string $number, \App\Inventory\EsimQr $qr): JsonResponse
    {
        $line = self::find($number);
        if ($line === null) {
            return Neutral::error('not_found', 'No BSS line with this number.', [], 404);
        }
        $channel = $request->attributes->get('channel');
        $reason = trim((string) $request->query('reason', '')) ?: 'eSIM QR for the customer';
        try {
            $d = $qr->forLine($line, $channel->name.' (API)'.($request->filled('user') ? ' user '.mb_substr((string) $request->query('user'), 0, 40) : ''), $reason);
        } catch (\InvalidArgumentException $e) {
            return Neutral::error('not_found', $e->getMessage(), [], 404);
        }

        return response()->json(['esim' => ['number' => $line->msisdn, 'iccid' => $d['iccid'], 'activation_code' => $d['code'],
            'smdp_address' => $d['smdp'], 'matching_id' => $d['matching_id'], 'qr_svg' => $d['svg']]])->header('Cache-Control', 'no-store, private');
    }

    /** Correct an open port-in (the network asked for a fix). Account number and PIN only when they change. */
    public function portFix(Request $request, string $number, LineService $lines): JsonResponse
    {
        $line = self::find($number);
        $port = $line?->portIn;
        if ($port === null || ! $port->open()) {
            return Neutral::error('not_found', 'No open port-in for this number.', [], 404);
        }
        $p = (array) $request->all();
        $form = new Request(['port_account' => $p['account'] ?? '', 'port_pin' => $p['pin'] ?? '', 'port_first_name' => $p['first_name'] ?? '',
            'port_last_name' => $p['last_name'] ?? '', 'port_street1' => $p['address1'] ?? '', 'port_street2' => $p['address2'] ?? '', 'port_city' => $p['city'] ?? '',
            'port_state' => $p['state'] ?? '', 'port_zip' => $p['zip'] ?? '', 'port_authorized_by' => $p['authorized_by'] ?? '']);
        try {
            $d = \App\Http\Controllers\Staff\CustomerController::completePort(\App\Http\Controllers\Staff\CustomerController::portFields($form, true) + ['msisdn' => $port->msisdn], $line->customer);
            $lines->fixPort($port, $d, $request->attributes->get('channel')->name.' (API)');
        } catch (\Illuminate\Validation\ValidationException $e) {
            return Neutral::error('invalid', 'Please fix the highlighted fields.', $e->errors());
        } catch (LineProblem $e) {
            return Neutral::error('refused', $e->getMessage(), [], 502);
        }

        return response()->json(['ok' => true, 'message' => 'Port-in details sent again.', 'line' => Neutral::line($line->fresh())]);
    }

    public function portCancel(Request $request, string $number, LineService $lines): JsonResponse
    {
        $line = self::find($number);
        $port = $line?->portIn;
        if ($port === null || ! $port->open()) {
            return Neutral::error('not_found', 'No open port-in for this number.', [], 404);
        }
        $reason = mb_substr(trim((string) $request->input('reason', '')), 0, 150) ?: 'asked by the dealer';
        try {
            $lines->cancelPort($port, $request->attributes->get('channel')->name.' (API)', 'cancelled: '.$reason);
        } catch (LineProblem $e) {
            return Neutral::error('refused', $e->getMessage(), [], 502);
        }

        return response()->json(['ok' => true, 'message' => 'Port-in cancelled. The number stays with the old carrier.', 'line' => Neutral::line($line->fresh())]);
    }

    public static function find(string $number): ?Line
    {
        $n = substr(preg_replace('/\D/', '', $number), -10);

        return strlen($n) === 10 ? Line::where('msisdn', $n)->latest('id')->first() : null;
    }
}

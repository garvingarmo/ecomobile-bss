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

    public static function find(string $number): ?Line
    {
        $n = substr(preg_replace('/\D/', '', $number), -10);

        return strlen($n) === 10 ? Line::where('msisdn', $n)->whereNotIn('status', ['failed'])->latest('id')->first() : null;
    }
}

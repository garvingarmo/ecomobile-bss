<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\Idempotent;
use App\Api\Neutral;
use App\Lines\LineProblem;
use App\Lines\LineService;
use App\Models\Line;
use App\Telgoo5\Bridge;
use App\Telgoo5\Unavailable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** A BSS line by its number: look-up, and top-up (renew, change plan, or restore after non-payment). */
class LineController
{
    public function show(string $number, Bridge $bridge): JsonResponse
    {
        $line = self::find($number);
        if ($bridge->routes($line)) {
            // a customer still run by the earlier system (or not loaded yet): its record is read there (it wins)
            try {
                $d = $bridge->lookup($number, $line);
            } catch (Unavailable) {
                return self::busy();
            }
            if ($d !== null) {
                return response()->json(['line' => self::bridged($bridge->view($d, $line))]);
            }
        }

        return $line ? response()->json(['line' => Neutral::line($line)]) : Neutral::error('not_found', 'No BSS line with this number.', [], 404);
    }

    /**
     * A line by its enrollment ID (owner, Dec 14 2026: the dealer portal keys lines on it): the BSS's EN + 7 digits, or
     * the earlier system's ID. Same answer as GET /lines/{number}.
     */
    public function byEnrollment(string $id, Bridge $bridge): JsonResponse
    {
        $id = strtoupper($id);
        $line = Line::where('enrollment_id', $id)->orWhere('t5_enrollment_id', $id)->latest('id')->first();

        return $this->answer($line, $bridge, $line?->t5_enrollment_id ? ['enrollment_id' => $line->t5_enrollment_id]
            : (preg_match('/^EN\d{7}$/', $id) ? null : ['enrollment_id' => $id]));
    }

    /** A line by its SIM (ICCID; a trailing F is ignored). Same answer as GET /lines/{number}. */
    public function bySim(string $iccid, Bridge $bridge): JsonResponse
    {
        $iccid = rtrim(strtoupper($iccid), 'F');
        $line = Line::where('iccid', $iccid)->latest('id')->first();

        return $this->answer($line, $bridge, $line?->t5_enrollment_id ? ['enrollment_id' => $line->t5_enrollment_id] : ['sim' => $iccid]);
    }

    /**
     * A line found in the BSS, or to read in the earlier system ($by): a line that system still runs is read there (it
     * wins, as by number); one the BSS does not have yet is copied in first, so it has its permanent enrollment ID.
     */
    private function answer(?Line $line, Bridge $bridge, ?array $by): JsonResponse
    {
        if ($by !== null && $bridge->routes($line)) {
            try {
                $d = $bridge->info($by);
            } catch (Unavailable) {
                return self::busy();
            }
            if ($d !== null) {
                if ($line === null) {
                    try {
                        $line = app(\App\Telgoo5\Mirror::class)->sync($d, 'api lookup');
                    } catch (\Throwable $e) {
                        report($e);
                    }
                } else {
                    $bridge->compare($line, $d);
                }

                return response()->json(['line' => self::bridged($bridge->view($d, $line?->fresh()))]);
            }
        }

        return $line ? response()->json(['line' => Neutral::line($line->fresh())]) : Neutral::error('not_found', 'No line with this ID.', [], 404);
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
            $bridge = app(Bridge::class);
            if ($bridge->routes($line)) {
                return self::bridgedTopUp($request, $bridge, $number, $reference, $line);
            }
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

    /**
     * POST /lines/{number}/top-ups {reference, addon}: a data or international calling top-up the caller was paid for. Lines
     * run by the current activation system only for now. (Free top-ups are given by EcoMobile staff, not through the API.)
     */
    public function addTopup(Request $request, string $number): JsonResponse
    {
        $reference = trim((string) $request->input('reference'));
        if (! preg_match('/^[A-Za-z0-9._:-]{1,64}$/', $reference)) {
            return Neutral::error('invalid', 'Send your own reference (1-64 letters, digits, . _ : -).', ['reference' => 'Required.']);
        }

        return Idempotent::run($request->attributes->get('channel'), 'add_topup', $reference, function () use ($request, $number, $reference) {
            $channel = $request->attributes->get('channel');
            $addon = \App\Models\Plan::where('kind', 'addon')->where('status', 'active')->where('code', (string) $request->input('addon'))->first();
            if ($addon === null) {
                return Neutral::error('invalid', 'Unknown top-up code.', ['addon' => 'Unknown.']);
            }
            $line = self::find($number);
            $bridge = app(Bridge::class);
            if (! $bridge->routes($line)) {
                return Neutral::error('invalid', 'Top-ups for this line are not available here yet.', ['number' => 'Not available.']);
            }
            try {
                $r = $bridge->addTopup($number, $addon, false, $channel->code.':'.$reference, $channel->name.' (API)', $line);
            } catch (Unavailable) {
                return self::busy();
            }
            if (! $r['ok']) {
                $status = ['not_found' => 404, 'invalid' => 422][$r['code']] ?? 502;

                return $status === 502 ? response()->json(['ok' => false, 'unknown' => $r['code'] === 'unknown', 'message' => Neutral::text($r['message'])], 502)
                    : Neutral::error($r['code'], $r['message'], $status === 422 ? ['addon' => 'Not added.'] : [], $status);
            }

            return response()->json(['ok' => true, 'message' => Neutral::text($r['message']), 'line' => self::bridged($bridge->view($r['info'], $line))]);
        });
    }

    /** The eSIM's QR data (activation code) for the dealer to show the customer. Logged with who and why, like staff looks. */
    public function esim(Request $request, string $number, \App\Inventory\EsimQr $qr): JsonResponse
    {
        $line = self::find($number);
        $channel = $request->attributes->get('channel');
        $reason = trim((string) $request->query('reason', '')) ?: 'eSIM QR for the customer';
        $bridge = app(Bridge::class);
        if ($bridge->routes($line)) {
            try {
                $d = $bridge->esim($number, $channel->name.' (API)'.($request->filled('user') ? ' user '.mb_substr((string) $request->query('user'), 0, 40) : ''), $reason);
            } catch (Unavailable) {
                return self::busy();
            }
            if ($d === null) {
                return Neutral::error('not_found', 'No line with this number.', [], 404);
            }
            if ($d['code'] === '') {
                return Neutral::error('not_found', 'This line has no eSIM QR code.', [], 404);
            }

            return response()->json(['esim' => ['number' => $d['number'], 'iccid' => $d['iccid'], 'activation_code' => $d['code'],
                'smdp_address' => $d['smdp'], 'matching_id' => $d['matching_id'], 'qr_svg' => $d['svg']]])->header('Cache-Control', 'no-store, private');
        }
        if ($line === null) {
            return Neutral::error('not_found', 'No BSS line with this number.', [], 404);
        }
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
        $bridge = app(Bridge::class);
        if ($bridge->routes($line)) {
            $in = array_map(fn ($v) => mb_substr(trim((string) $v), 0, 60), array_intersect_key((array) $request->all(),
                array_flip(['account', 'pin', 'first_name', 'last_name', 'address1', 'address2', 'city', 'state', 'zip'])));
            if (! array_filter($in, fn ($v) => $v !== '')) {
                return Neutral::error('invalid', 'Send the details to correct.', ['account' => 'Nothing to send.']);
            }
            if (($in['zip'] ?? '') !== '' && ! preg_match('/^\d{5}$/', $in['zip'])) {
                return Neutral::error('invalid', 'ZIP must be 5 digits.', ['zip' => 'Invalid.']);
            }
            if (($in['state'] ?? '') !== '' && ! preg_match('/^[A-Za-z]{2}$/', $in['state'])) {
                return Neutral::error('invalid', 'State must be 2 letters.', ['state' => 'Invalid.']);
            }

            return self::bridgedPort(fn () => $bridge->portFix($number, $in), $bridge, $number, $line);
        }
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
        $bridge = app(Bridge::class);
        if ($bridge->routes($line)) {
            return self::bridgedPort(fn () => $bridge->portCancel($number), $bridge, $number, $line);
        }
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

    /** A line from the earlier system in the API's words (no internal names). */
    private static function bridged(array $view): array
    {
        $view['plan_name'] = Neutral::text($view['plan_name']);

        return $view;
    }

    private static function busy(): JsonResponse
    {
        return Neutral::error('unavailable', 'The line could not be reached right now. Nothing was changed; please try again in a minute.', [], 503);
    }

    /** Top-up of a line still run by the earlier system: money passed through to the line (renewals of a family member: to its main line). */
    private static function bridgedTopUp(Request $request, Bridge $bridge, string $number, string $reference, ?Line $line): JsonResponse
    {
        $amount = $request->input('amount_cents');
        if ($amount === null || ! is_numeric($amount) || (int) $amount < 1 || (int) $amount > 500000) {
            return Neutral::error('invalid', $request->filled('plan') && $amount === null
                ? 'For this line send amount_cents (plan changes are not available here yet).' : 'amount_cents: a whole number of cents, 1 to 500000.',
                ['amount_cents' => 'Required.']);
        }
        $by = $request->attributes->get('channel')->name.' (API)';
        try {
            $r = $bridge->topUp($number, (int) $amount, $request->attributes->get('channel')->code.':'.$reference, $by, $line);
        } catch (Unavailable) {
            return self::busy();
        }
        if (! $r['ok']) {
            $status = ['not_found' => 404, 'invalid' => 422][$r['code']] ?? 502;
            if ($status !== 502) {
                return Neutral::error($r['code'], $r['message'], $status === 422 ? ['number' => 'Not topped up.'] : [], $status);
            }

            return response()->json(['ok' => false, 'applied' => false, 'unknown' => ! empty($r['unknown']), 'message' => Neutral::text($r['message'])], 502);
        }
        $view = self::bridged($bridge->view($r['info'], $line));

        return response()->json(['ok' => true, 'applied' => true, 'message' => Neutral::text($r['message']), 'wallet_cents' => $view['balance_cents'], 'line' => $view]);
    }

    private static function bridgedPort(callable $fn, Bridge $bridge, string $number, ?Line $line): JsonResponse
    {
        try {
            $r = $fn();
        } catch (Unavailable) {
            return self::busy();
        }
        if (! $r['ok']) {
            return $r['code'] === 'not_found' ? Neutral::error('not_found', 'No open port-in for this number.', [], 404)
                : Neutral::error($r['code'], $r['message'], [], 502);
        }
        try {
            $d = $bridge->info(['mdn' => Bridge::ten($number)]);
        } catch (Unavailable) {
            $d = null;
        }

        return response()->json(['ok' => true, 'message' => Neutral::text($r['message']), 'line' => $d ? self::bridged($bridge->view($d, $line)) : null]);
    }

    public static function find(string $number): ?Line
    {
        $n = substr(preg_replace('/\D/', '', $number), -10);

        return strlen($n) === 10 ? Line::where('msisdn', $n)->latest('id')->first() : null;
    }
}

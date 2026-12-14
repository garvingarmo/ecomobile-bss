<?php

namespace App\Carriers;

use App\Jobs\ProcessCarrierRequest;
use App\Models\Carrier;
use App\Support\Settings;
use App\Models\CarrierFunction;
use App\Models\CarrierRequest;
use App\Suppliers\ActivationRequest;
use App\Suppliers\Address;
use App\Suppliers\Outcome;
use App\Suppliers\SupplierResult;
use App\Suppliers\Suppliers;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Stores every carrier request before sending it, and sends it when the carrier can take it (owner, Dec 3 2026: while
 * a carrier is paused or its API is down, requests are stored and queued, nothing is lost).
 *
 * - Carrier paused / not live, or marked down by the circuit breaker: the request waits.
 * - Same sequence_key (e.g. one line): strictly in order; a later request waits for the earlier one.
 * - Rate limit per carrier per second.
 * - A lookup with no answer is tried again later; a change with no answer becomes "unclear" and is NEVER resent
 *   automatically: staff check the line, then resend or mark it done.
 */
class RequestQueue
{
    /** Functions that start a new line. */
    public const ACTIVATIONS = ['activate', 'port_in'];

    public function __construct(private readonly Suppliers $suppliers) {}

    /**
     * @param  array<string, mixed>  $args  the function's arguments (see self::call)
     *
     * @throws CarrierUnavailable when $refuseIfUnavailable and the carrier cannot take it now
     */
    public function submit(string $carrier, string $function, array $args, string $by, ?string $sequenceKey = null,
        ?string $orderRef = null, ?\DateTimeInterface $expiresAt = null, bool $refuseIfUnavailable = false): CarrierRequest
    {
        $c = Carrier::where('code', $carrier)->first() ?? throw new InvalidArgumentException("Unknown carrier {$carrier}.");
        if ($c->status === 'retired') {
            throw new InvalidArgumentException("Carrier {$carrier} is retired.");
        }
        if (! array_key_exists($function, Functions::ALL)) {
            throw new InvalidArgumentException("Unknown function {$function}.");
        }
        $enabled = CarrierFunction::where('carrier_id', $c->id)->where('function', $function)->value('enabled');
        if (! $enabled) {
            throw new InvalidArgumentException("{$function} is not switched on for carrier {$carrier}.");
        }
        // Activations and port-ins to a carrier that is paused or down: refused, unless the setting says queue (owner, Dec 4 2026).
        if (in_array($function, self::ACTIVATIONS, true) && Settings::get('carriers.activations_when_down') === 'refuse') {
            $refuseIfUnavailable = true;
        }
        if ($refuseIfUnavailable && ! $c->sending()) {
            throw new CarrierUnavailable("Carrier {$carrier} cannot take requests now ({$c->waitReason()}).");
        }

        $request = CarrierRequest::create([
            'uuid' => (string) Str::uuid(), 'carrier' => $carrier, 'function' => $function, 'payload' => $args,
            'sequence_key' => $sequenceKey, 'order_ref' => $orderRef, 'status' => 'waiting',
            'expires_at' => $expiresAt, 'created_by' => mb_substr($by, 0, 150),
            'wait_reason' => $c->waitReason(),
        ]);

        if ($c->sending()) {
            ProcessCarrierRequest::dispatch($request->id)->afterCommit();
        }

        return $request;
    }

    /** Try to send one request now. Safe to call more than once: only a waiting request is sent. */
    public function process(int $id): void
    {
        $lock = Cache::lock("carrier-request:{$id}", 120);
        if (! $lock->get()) {
            return;
        }

        try {
            $this->processLocked($id);
        } finally {
            $lock->release();
        }
    }

    private function processLocked(int $id): void
    {
        $r = CarrierRequest::find($id);
        if ($r === null || $r->status !== 'waiting' || ($r->not_before && $r->not_before->isFuture())) {
            return;
        }

        if ($r->expires_at && $r->expires_at->isPast()) {
            $r->update(['status' => 'expired', 'done_at' => now(), 'wait_reason' => 'too late: for staff']);

            return;
        }

        $c = Carrier::where('code', $r->carrier)->first();
        if ($c === null || ! $c->sending()) {
            $r->update(['wait_reason' => $c?->waitReason() ?? 'carrier missing']);

            return;
        }

        if ($r->sequence_key !== null && CarrierRequest::where('sequence_key', $r->sequence_key)->where('id', '<', $r->id)
            ->whereIn('status', ['waiting', 'sending', 'unclear'])->exists()) {
            $r->update(['wait_reason' => 'earlier request for the same line']);

            return;
        }

        $rateKey = "carrier-rate:{$c->code}";
        if (RateLimiter::tooManyAttempts($rateKey, max(1, (int) $c->setting('rate_per_second')))) {
            $r->update(['wait_reason' => 'rate limit', 'not_before' => now()->addSecond()]);
            if (config('queue.default') !== 'sync') {   // the every-minute tick picks it up otherwise
                ProcessCarrierRequest::dispatch($r->id)->delay(now()->addSecond());
            }

            return;
        }
        RateLimiter::hit($rateKey, 1);

        $claimed = CarrierRequest::whereKey($r->id)->where('status', 'waiting')
            ->update(['status' => 'sending', 'attempts' => $r->attempts + 1, 'wait_reason' => null, 'updated_at' => now()]);
        if ($claimed !== 1) {
            return;
        }
        $r->refresh();

        try {
            $result = $this->call($c->code, $r->function, $r->payload);
        } catch (Throwable $e) {
            // Not the carrier's answer (e.g. a request that is not built / confirmed yet): refused, breaker untouched.
            $r->update(['status' => 'refused', 'done_at' => now(), 'result' => ['outcome' => 'refused', 'error' => mb_substr($e->getMessage(), 0, 300)]]);

            return;
        }

        $this->breaker($c, $result);

        $stored = [
            'outcome' => $result->outcome->value,
            'data' => array_diff_key($result->data, array_flip(['puk1', 'puk2', 'pin1', 'pin2'])),
            'warnings' => $result->warnings,
            'error_code' => $result->errorCode,
            'error' => $result->errorMessage,
        ];

        if ($result->ok()) {
            $r->update(['status' => 'done', 'done_at' => now(), 'result' => $stored, 'transaction_id' => $result->transactionId]);
        } elseif ($result->outcome === Outcome::Failed) {
            $r->update(['status' => 'refused', 'done_at' => now(), 'result' => $stored, 'transaction_id' => $result->transactionId]);
        } elseif (! Functions::changes($r->function)) {
            // A lookup with no answer: try again later.
            $r->update(['status' => 'waiting', 'not_before' => now()->addSeconds((int) $c->setting('breaker_retry_seconds')),
                'wait_reason' => 'no answer, will retry', 'result' => $stored, 'transaction_id' => $result->transactionId]);
        } else {
            // A change with no answer: never resent automatically.
            $r->update(['status' => 'unclear', 'result' => $stored, 'transaction_id' => $result->transactionId,
                'wait_reason' => 'no answer: check the line, then resend or mark done']);
            Log::warning('Carrier request unclear', ['carrier' => $c->code, 'request' => $r->uuid, 'function' => $r->function]);
        }
    }

    /** Every minute: reopen carriers marked down, expire late requests, send what is due. */
    public function tick(int $max = 200): int
    {
        foreach (Carrier::where('circuit', 'open')->get() as $c) {
            if ($c->circuit_opened_at === null || $c->circuit_opened_at->addSeconds((int) $c->setting('breaker_retry_seconds'))->isPast()) {
                // Try again: one more failure marks it down again.
                $c->forceFill(['circuit' => 'closed', 'failures_in_row' => max(0, (int) $c->setting('breaker_failures') - 1)])->save();
            }
        }

        CarrierRequest::where('status', 'waiting')->whereNotNull('expires_at')->where('expires_at', '<', now())
            ->update(['status' => 'expired', 'done_at' => now(), 'wait_reason' => 'too late: for staff']);

        $sending = Carrier::whereIn('status', ['live', 'sandbox'])->where('circuit', 'closed')->pluck('code');
        $due = CarrierRequest::where('status', 'waiting')->whereIn('carrier', $sending)
            ->where(fn ($q) => $q->whereNull('not_before')->orWhere('not_before', '<=', now()))
            ->orderBy('id')->limit($max)->pluck('id');

        foreach ($due as $id) {
            ProcessCarrierRequest::dispatch($id);
        }

        return $due->count();
    }

    /** Staff: an unclear change was checked at the carrier and did NOT happen: send it again. */
    public function resend(CarrierRequest $r, string $by): bool
    {
        return $this->staffMove($r, ['unclear', 'refused', 'expired'], 'waiting', $by, ['not_before' => null, 'done_at' => null]);
    }

    /** Staff: an unclear change was checked at the carrier and DID happen. */
    public function markDone(CarrierRequest $r, string $by): bool
    {
        return $this->staffMove($r, ['unclear'], 'done', $by, ['done_at' => now()]);
    }

    public function cancel(CarrierRequest $r, string $by): bool
    {
        return $this->staffMove($r, ['waiting', 'unclear'], 'cancelled', $by, ['done_at' => now()]);
    }

    private function staffMove(CarrierRequest $r, array $from, string $to, string $by, array $extra): bool
    {
        $moved = CarrierRequest::whereKey($r->id)->whereIn('status', $from)
            ->update(['status' => $to, 'resolved_by' => mb_substr($by, 0, 150), 'wait_reason' => null, 'updated_at' => now()] + $extra);
        if ($moved === 1 && $to === 'waiting') {
            ProcessCarrierRequest::dispatch($r->id)->afterCommit();
        }

        return $moved === 1;
    }

    private function breaker(Carrier $c, SupplierResult $result): void
    {
        $noAnswer = $result->unknown() && (in_array($result->errorCode, ['NO_ANSWER', 'BAD_ANSWER'], true)
            || str_starts_with((string) $result->errorCode, 'HTTP_5'));

        if (! $noAnswer) {
            if ($c->failures_in_row > 0 || $c->circuit !== 'closed' || $c->last_ok_at === null || $c->last_ok_at->lt(now()->subMinute())) {
                $c->forceFill(['failures_in_row' => 0, 'circuit' => 'closed', 'last_ok_at' => now()])->save();
            }

            return;
        }

        $failures = $c->failures_in_row + 1;
        $open = $failures >= (int) $c->setting('breaker_failures');
        $c->forceFill(['failures_in_row' => $failures] + ($open ? ['circuit' => 'open', 'circuit_opened_at' => now()] : []))->save();
        if ($open) {
            Log::error('Carrier marked down', ['carrier' => $c->code, 'failures' => $failures]);
        }
    }

    /** Runs one standard function through the carrier's adapter. */
    private function call(string $carrier, string $function, array $a): SupplierResult
    {
        $s = $this->suppliers->get($carrier);
        $method = Functions::method($function) ?? throw new InvalidArgumentException("{$function} is not built yet.");

        return match ($method) {
            'querySim' => $s->querySim($a['iccid']),
            'lineInquiry' => $s->lineInquiry($a['msisdn']),
            'activate' => $s->activate(new ActivationRequest($a['iccid'], $a['zip'], $a['plan_code'], $a['imei'] ?? null,
                $a['label'] ?? null, isset($a['e911']) ? self::address($a['e911']) : null)),
            'purchasePlan' => $s->purchasePlan($a['msisdn'], $a['plan_code'], isset($a['e911']) ? self::address($a['e911']) : null),
            'changePlan' => $s->changePlan($a['msisdn'], $a['iccid'], $a['plan_code'], isset($a['e911']) ? self::address($a['e911']) : null),
            'changeBillingCode' => $s->changeBillingCode($a['msisdn'], $a['billing_code']),
            'suspend' => $s->suspend($a['msisdn']),
            'restore' => $s->restore($a['msisdn']),
            'deactivate' => $s->deactivate($a['msisdn'], $a['iccid'] ?? null),
            'updateE911' => $s->updateE911($a['msisdn'], self::address($a['address']), $a['iccid'] ?? null),
            'adjustBalance' => $s->adjustBalance($a['msisdn'], $a['iccid'], $a['unit'], (int) $a['amount']),
            default => throw new InvalidArgumentException("No call for {$method}."),
        };
    }

    private static function address(array $a): Address
    {
        return new Address($a['street1'], $a['street2'] ?? null, $a['city'], $a['state'], $a['zip']);
    }
}

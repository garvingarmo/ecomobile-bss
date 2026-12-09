<?php

namespace App\Orders;

use App\Lines\LineProblem;
use App\Lines\LineService;
use App\Models\OrderLine;
use App\Support\Settings;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Follows order lines that are not finished (dealer portal's line watch, docs/portal-activation-spec.md):
 * - checking: the carrier did not answer the activation; the SIM is checked every minute for activation.noanswer_minutes
 *   (in use → activated, number to enter; still free after the window → not activated, SIM freed);
 * - waiting on a paid order: the top-up did not go through (or the number is not known yet); retried every minute for
 *   15 minutes, every 5 minutes up to 6 hours, then hourly; flagged after activation.watch_alert_minutes; given up after
 *   activation.watch_give_up_hours (the line stays as it is at the carrier, flagged for staff).
 * Lines waiting for payment on an unpaid order, and port-ins (lines:check-ports), are not watched here.
 */
final class OrderWatch
{
    public const BY = 'orders:watch';

    public function __construct(private readonly LineService $lines) {}

    /** @return array{checked: int, activated: int, failed: int, alerted: int, gave_up: int} */
    public function run(int $limit = 20): array
    {
        $c = ['checked' => 0, 'activated' => 0, 'failed' => 0, 'alerted' => 0, 'gave_up' => 0];
        // Safety net: an API order queued more than a minute ago whose run was missed (e.g. the request ended early).
        foreach (\App\Models\Order::where('status', 'queued')->where('updated_at', '<', now()->subMinute())->limit(5)->get() as $order) {
            try {
                app(OrderService::class)->runQueued($order);
            } catch (Throwable $e) {
                Log::warning('Order watch: queued order failed to run', ['order' => $order->id, 'error' => mb_substr($e->getMessage(), 0, 300)]);
            }
        }
        $due = OrderLine::with(['order', 'line.carrier', 'line.plan'])->whereIn('status', ['checking', 'waiting', 'port_pending'])
            ->whereNotNull('next_check_at')->where('next_check_at', '<=', now())->orderBy('next_check_at')->limit($limit)->get();
        foreach ($due as $ol) {
            try {
                $r = $this->check($ol, self::BY);
                $c['checked']++;
                $c[$r] = ($c[$r] ?? 0) + 1;
            } catch (Throwable $e) {
                Log::warning('Order watch: line check failed', ['order_line' => $ol->id, 'error' => mb_substr($e->getMessage(), 0, 300)]);
                $ol->update(['next_check_at' => now()->addMinutes(5)]);
            }
        }

        return $c;
    }

    /** One line, now (also the "Check now" button). Returns what happened: activated, failed, alerted, gave_up or waiting. */
    public function check(OrderLine $ol, string $by): string
    {
        $line = $ol->line;
        $order = $ol->order;
        $age = $ol->created_at->diffInMinutes(now());
        $ol->increment('checks');
        $result = 'waiting';

        if ($ol->t5_enrollment_id !== null) {
            // created through Telgoo5: Telgoo5 is asked (App\Telgoo5\Activation)
            try {
                $result = app(\App\Telgoo5\Activation::class)->watch($ol);
            } catch (\App\Telgoo5\Unavailable) {
                $ol->update(['next_check_at' => now()->addMinutes(5)]);
            }
            $ol->refresh();
            $line = $ol->line;
        } elseif ($ol->status === 'checking' && $line) {
            $found = $this->lines->recheckActivation($line, $by);
            if ($found === 'activated') {
                $result = 'activated';
                $line->refresh();
                $this->recordWaiting($ol, $line, $order->paid);
            } elseif ($found === 'free' && $age >= (int) Settings::get('activation.noanswer_minutes')) {
                $this->lines->abandonActivation($line, $by, 'no answer from the carrier, and the SIM is still free after '.$age.' minutes.');
                $ol->update(['status' => 'failed', 'lock_key' => null, 'next_check_at' => null,
                    'message' => 'Not activated: no answer from the carrier and the SIM is still free. Not charged; the SIM can be used again.']);
                $result = 'failed';
            } else {
                $ol->update(['next_check_at' => now()->addMinute()]);
            }
        } elseif ($ol->status === 'waiting' && $line) {
            $line->refresh();
            if ($line->status === 'pending_payment' && $line->msisdn && $order->paid) {
                try {
                    $this->lines->topUpFromWallet($line, $line->plan, $by);
                } catch (LineProblem) {
                    // kept in the line's attention; tried again later
                }
                $line->refresh();
            }
            if (in_array($line->status, ['active', 'hotlined'], true)) {
                $ol->update(['status' => 'active', 'msisdn' => $line->msisdn, 'next_check_at' => null, 'message' => 'Activated.'.($ol->checks > 1 ? ' (completed by the order watch)' : '')]);
                $result = 'activated';
            } else {
                $this->recordWaiting($ol, $line, $order->paid);
            }
        }

        if (in_array($ol->status, ['checking', 'waiting'], true)) {
            $minutes = $ol->created_at->diffInMinutes(now());
            if ($ol->t5_enrollment_id !== null && $minutes >= 60 * (int) Settings::get('activation.watch_give_up_hours')) {
                // Telgoo5 lines are never given up by themselves (owner's give-up order: debit the customer, Inactive, refund): staff decide
                if ($line && ! str_starts_with((string) $line->attention, 'Urgent')) {
                    $line->update(['attention' => 'Urgent: not finished after '.Settings::get('activation.watch_give_up_hours').' hours in Telgoo5. Staff: finish it or give it up in Telgoo5.']);
                    Log::warning('Order watch: Telgoo5 line not finished', ['order' => $order->id, 'order_line' => $ol->id, 'enrollment' => $ol->t5_enrollment_id]);
                }
                $ol->update(['next_check_at' => now()->addHours(6)]);
            } elseif ($minutes >= 60 * (int) Settings::get('activation.watch_give_up_hours')) {
                $ol->update(['status' => 'cancelled', 'next_check_at' => null, 'lock_key' => null,
                    'message' => 'Gave up after '.Settings::get('activation.watch_give_up_hours').' hours: '.($line?->attention ?? 'not finished').' Staff: finish or disconnect the line.']);
                $line?->update(['attention' => 'Urgent: the order gave up on this line. Finish it (number, top-up) or disconnect it at the carrier.']);
                Log::warning('Order watch: gave up on a line', ['order' => $order->id, 'order_line' => $ol->id, 'line' => $line?->id]);
                $result = 'gave_up';
            } elseif ($ol->alerted_at === null && $minutes >= (int) Settings::get('activation.watch_alert_minutes')) {
                $ol->update(['alerted_at' => now()]);
                Log::warning('Order watch: line still waiting', ['order' => $order->id, 'order_line' => $ol->id, 'line' => $line?->id, 'minutes' => $minutes]);
                $result = $result === 'waiting' ? 'alerted' : $result;
            }
        }

        $order->refreshStatus();
        if ($order->kind === 'new' && $order->customerRecord && $order->customerRecord->status === 'pending'
            && $order->lines()->whereIn('status', ['active', 'waiting'])->exists()) {
            $order->customerRecord->update(['status' => 'active']);
        }

        return $result;
    }

    /** A line that is through at the carrier but not finished: why it waits, and when it is checked next. */
    private function recordWaiting(OrderLine $ol, $line, bool $paid): void
    {
        $watched = $paid;   // an unpaid order waits for Top up on the line: nothing to retry
        $message = ! $line->msisdn ? 'Activated at the carrier; its answer was lost: enter the number on the line page.'
            : ($paid ? 'Activated; the top-up has not gone through yet: '.($line->attention ?? 'trying again.') : 'Activated; waiting for payment (Top up on the line).');
        $ol->update(['status' => 'waiting', 'msisdn' => $line->msisdn, 'message' => mb_substr($message, 0, 255),
            'next_check_at' => $watched ? now()->add(self::interval($ol->created_at)) : null]);
    }

    /** 1 minute for the first 15 minutes, 5 minutes up to 6 hours, then hourly. */
    public static function interval(\DateTimeInterface $since): \DateInterval
    {
        $m = \Illuminate\Support\Carbon::instance($since)->diffInMinutes(now());

        return new \DateInterval($m < 15 ? 'PT1M' : ($m < 360 ? 'PT5M' : 'PT1H'));
    }
}

<?php

namespace App\Notices;

use App\Mail\NoticeMail;
use App\Models\CardCharge;
use App\Models\Customer;
use App\Models\CustomerCard;
use App\Models\CustomerNotice;
use App\Models\Line;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Receipts and notices to customers (owner, Dec 14 2026): accounts the BSS runs only (Telgoo5 sends its own to the
 * customers it runs). Transactional notices follow the account's settings: email when "Transactional email" is on and
 * there is an address; SMS through App\Sms\Sms (Twilio) when "Transactional SMS" is on, else kept as "waiting" until a
 * provider is set up. Every notice is logged
 * per channel (customer_notices) with a key, so it is never sent twice. Words: EcoMobile only, no internal names.
 */
class Notices
{
    /** A payment into the account wallet (card charge or a payment staff took). */
    public function payment(Customer $c, int $cents, string $method, string $key, ?string $reference = null): void
    {
        $this->send($c, 'payment', $key, null, 'EcoMobile payment receipt', 'Thank you for your payment', [
            'We received your payment. It is on your EcoMobile account balance and pays your plan renewals.',
        ], array_filter(['Amount' => $this->money($cents), 'Paid by' => $method, 'Account' => $c->accountLabel(), 'Date' => now()->format('M j, Y g:i A'),
            'Reference' => $reference, 'Account balance' => $this->money((int) $c->fresh()->wallet_cents)]),
            'EcoMobile: payment of '.$this->money($cents).' received ('.$method.'). Account '.$c->accountLabel().'. Thank you.');
    }

    public function refund(Customer $c, CardCharge $charge, int $cents, string $key): void
    {
        $card = $charge->card?->label() ?? 'your card';
        $this->send($c, 'refund', $key, null, 'EcoMobile refund', 'Your refund is on its way', [
            'We refunded '.$this->money($cents).' to '.$card.'. Your bank usually shows it within 5 to 10 business days.',
        ], ['Amount' => $this->money($cents), 'To' => $card, 'Account' => $c->accountLabel(), 'Date' => now()->format('M j, Y')],
            'EcoMobile: '.$this->money($cents).' refunded to '.$card.'. It can take 5-10 business days to show.');
    }

    /** A few days before a plan ends: how it will be paid, or what to do. */
    public function reminder(Line $line, int $priceCents, bool $autopay, ?CustomerCard $card, bool $covered): void
    {
        $c = $line->customer;
        $date = $line->paid_through->format('M j, Y');
        $how = match (true) {
            $autopay && $card !== null => 'Autopay will charge '.$card->label().' for what your balance does not cover. Nothing to do.',
            $covered => 'Your account balance covers it. Nothing to do.',
            default => 'Please pay before then to keep your service: at your EcoMobile store, or by calling customer care.',
        };
        $this->send($c, 'reminder', 'reminder-'.$line->id.'-'.$line->paid_through->toDateString(), $line, 'Your EcoMobile plan renews on '.$date,
            'Your plan renews soon', ['Your plan for '.$line->number().' renews on '.$date.'.', $how],
            ['Line' => $line->number(), 'Plan' => $line->plan->name, 'Renews on' => $date, 'Renewal price' => $this->money($priceCents)],
            'EcoMobile: your plan for '.$line->number().' renews '.$date.' ('.$this->money($priceCents).'). '.$how);
    }

    public function renewed(Line $line, int $cents, string $key): void
    {
        $until = $line->paid_through?->format('M j, Y');
        $this->send($line->customer, 'renewed', $key, $line, 'Your EcoMobile plan is renewed', 'Your plan is renewed', [
            'Your plan for '.$line->number().' is renewed'.($until ? ' until '.$until : '').'. It was paid from your account balance.',
        ], array_filter(['Line' => $line->number(), 'Plan' => $line->plan->name, 'Paid' => $this->money($cents), 'Good until' => $until,
            'Account balance' => $this->money((int) $line->customer->fresh()->wallet_cents)]),
            'EcoMobile: '.$line->number().' renewed'.($until ? ' until '.$until : '').' ('.$this->money($cents).').');
    }

    public function autopayFailed(Customer $c, CustomerCard $card, int $cents, ?Line $line): void
    {
        $this->send($c, 'autopay_failed', 'autopay-failed-'.$c->id.'-'.now()->toDateString(), $line, 'EcoMobile autopay: your card was declined',
            'We could not charge your card', ['Autopay tried to charge '.$this->money($cents).' to '.$card->label().' for your plan renewal, and the card was declined. We will try again tomorrow.',
                'To keep your service, update your card or pay at your EcoMobile store or by calling customer care.'],
            ['Card' => $card->label(), 'Amount' => $this->money($cents)] + ($line?->paid_through ? ['Plan ends' => $line->paid_through->format('M j, Y')] : []),
            'EcoMobile: autopay could not charge '.$card->label().' ('.$this->money($cents).'). We will try again tomorrow; update your card to keep service.');
    }

    public function suspended(Line $line): void
    {
        $this->send($line->customer, 'suspended', 'suspended-'.$line->id.'-'.now()->toDateString(), $line, 'Your EcoMobile line is paused', 'Your line is paused',
            ['Your plan for '.$line->number().' ended without payment, so the line is paused. Pay your plan to turn it back on: your number is kept for now.'],
            ['Line' => $line->number(), 'Plan' => $line->plan->name],
            'EcoMobile: '.$line->number().' is paused (plan not paid). Pay your plan to turn it back on.');
    }

    /** Sends one notice by every channel the customer allows; logged per channel, once per key. */
    public function send(?Customer $c, string $event, string $key, ?Line $line, string $subject, string $heading, array $lines, array $facts, string $sms): void
    {
        $c = $c?->fresh();
        if ($c === null || $c->managed_by === 'telgoo5' || ($line && $line->managed_by === 'telgoo5')) {
            return;   // Telgoo5 notifies the customers it runs
        }
        $log = fn (string $channel, ?string $to, string $status, ?string $reason, string $body) => CustomerNotice::firstOrCreate(['key' => mb_substr($key, 0, 120), 'channel' => $channel],
            ['customer_id' => $c->id, 'line_id' => $line?->id, 'event' => $event, 'to' => $to, 'subject' => $channel === 'email' ? mb_substr($subject, 0, 150) : null,
                'body' => $body, 'status' => $status, 'reason' => $reason ? mb_substr($reason, 0, 255) : null]);

        if (! CustomerNotice::where('key', mb_substr($key, 0, 120))->where('channel', 'email')->exists()) {
            $text = implode("\n", array_merge($lines, array_map(fn ($k, $v) => $k.': '.$v, array_keys($facts), $facts)));
            if (! \App\Support\Settings::get('notices.email')) {
                $log('email', $c->email, 'skipped', 'Customer emails are off (Settings > Customer notifications)', $text);
            } elseif (config('mail.default') === 'log') {
                $log('email', $c->email, 'skipped', 'Email is not set up yet (Settings > Integrations > SendGrid): not sent', $text);
            } elseif (! $c->notify_txn_email) {
                $log('email', null, 'skipped', 'Transactional email is off for this account', $text);
            } elseif (! filter_var((string) $c->email, FILTER_VALIDATE_EMAIL)) {
                $log('email', null, 'skipped', 'No email address on the account', $text);
            } else {
                try {
                    Mail::to($c->email)->send(new NoticeMail($subject, $heading, $lines, $facts, $c->first_name ?: null));
                    $log('email', $c->email, 'sent', null, $text);
                } catch (Throwable $e) {
                    report($e);
                    $log('email', $c->email, 'failed', 'Not sent: '.$e->getMessage(), $text);
                }
            }
        }
        if (! CustomerNotice::where('key', mb_substr($key, 0, 120))->where('channel', 'sms')->exists()) {
            $to = $line?->msisdn ?? $c->phone;
            if (! $c->notify_txn_sms) {
                $log('sms', null, 'skipped', 'Transactional SMS is off for this account', $sms);
            } elseif (! $to) {
                $log('sms', null, 'skipped', 'No number to text', $sms);
            } elseif (! app(\App\Sms\Sms::class)->available($line)) {
                $log('sms', (string) $to, 'waiting', 'No SMS provider set up yet: written, not sent', $sms);
            } else {
                $r = app(\App\Sms\Sms::class)->send((string) $to, $sms, $line);
                $log('sms', (string) $to, $r['ok'] ? 'sent' : 'failed', $r['message'].($r['id'] ? ' · '.$r['id'] : ''), $sms);
            }
        }
    }

    private function money(int $cents): string
    {
        return '$'.number_format($cents / 100, 2);
    }
}

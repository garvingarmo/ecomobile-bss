<?php

namespace App\Mail;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

/**
 * How the BSS sends email (owner, Dec 14 2026): through SendGrid (SMTP relay with the API key, as SendGrid documents:
 * smtp.sendgrid.net, port 587, user "apikey") when it is switched on with a key and a from address; otherwise to the
 * server log. A test inbox redirects every email (testing; empty on the live server).
 */
final class MailSetup
{
    public static function usable(): bool
    {
        return (bool) config('services.sendgrid.enabled') && (string) config('services.sendgrid.api_key') !== ''
            && filter_var((string) config('mail.from.address'), FILTER_VALIDATE_EMAIL) && ! str_ends_with((string) config('mail.from.address'), '@example.com');
    }

    public static function apply(): void
    {
        if (self::usable()) {
            config(['mail.default' => 'smtp', 'mail.mailers.smtp' => array_merge((array) config('mail.mailers.smtp'), [
                'transport' => 'smtp', 'scheme' => null, 'host' => 'smtp.sendgrid.net', 'port' => 587,
                'username' => 'apikey', 'password' => (string) config('services.sendgrid.api_key'), 'timeout' => 20])]);
        } elseif (config('mail.default') !== 'array') {
            config(['mail.default' => 'log']);   // not set up: never a half-configured mailer
        }
        $to = (string) config('services.sendgrid.redirect_to');
        if ($to !== '' && filter_var($to, FILTER_VALIDATE_EMAIL)) {
            Mail::alwaysTo($to);
        }
    }

    /** Read-only: the key's permissions at SendGrid (it must allow mail.send), and what is still missing. */
    public static function test(): array
    {
        $key = (string) config('services.sendgrid.api_key');
        if ($key === '') {
            return ['tone' => 'bad', 'title' => 'Key missing', 'detail' => 'Enter the SendGrid API key (with Mail Send).'];
        }
        try {
            $r = Http::withToken($key)->acceptJson()->timeout(15)->get('https://api.sendgrid.com/v3/scopes');
        } catch (ConnectionException $e) {
            return ['tone' => 'bad', 'title' => 'No answer', 'detail' => 'SendGrid did not answer ('.mb_substr($e->getMessage(), 0, 100).').'];
        }
        if (! $r->successful()) {
            return ['tone' => 'bad', 'title' => $r->status() === 401 || $r->status() === 403 ? 'Key not accepted' : 'Refused',
                'detail' => 'SendGrid: '.($r->json('errors.0.message') ?? 'HTTP '.$r->status()).'.'];
        }
        if (! in_array('mail.send', (array) $r->json('scopes'), true)) {
            return ['tone' => 'bad', 'title' => 'Not allowed to send', 'detail' => 'SendGrid accepted the key, but it has no Mail Send permission. Give the key "Mail Send" in SendGrid (Settings > API Keys).'];
        }
        $from = (string) config('mail.from.address');
        $missing = array_filter(['a from address' => ! filter_var($from, FILTER_VALIDATE_EMAIL) || str_ends_with($from, '@example.com')]);
        $to = (string) config('services.sendgrid.redirect_to');

        return ['tone' => $missing ? 'bad' : 'ok', 'title' => $missing ? 'Almost ready' : 'Connected',
            'detail' => 'SendGrid accepted the key, with Mail Send.'.($missing ? ' Still to enter: '.implode(', ', array_keys($missing)).'.' : ' Sends as '.config('mail.from.name').' <'.$from.'>.')
                .(config('services.sendgrid.enabled') ? '' : ' Sending is off: email goes to the server log.').($to !== '' ? ' Test inbox on: every email goes to '.$to.'.' : '')];
    }
}

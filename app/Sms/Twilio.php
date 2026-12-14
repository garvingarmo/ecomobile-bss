<?php

namespace App\Sms;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/** Twilio's Messages API (owner, Dec 14 2026): customer SMS. Keys in Settings > Integrations > Twilio. */
class Twilio
{
    public const BASE = 'https://api.twilio.com/2010-04-01';

    public function configured(): bool
    {
        return (string) config('services.twilio.account_sid') !== '' && (string) config('services.twilio.auth_token') !== ''
            && ((string) config('services.twilio.from') !== '' || (string) config('services.twilio.messaging_service_sid') !== '');
    }

    public function usable(): bool
    {
        return $this->configured() && (bool) config('services.twilio.enabled');
    }

    /** @return array{ok: bool, id: ?string, message: string} */
    public function send(string $to, string $body): array
    {
        $sid = (string) config('services.twilio.account_sid');
        $mg = (string) config('services.twilio.messaging_service_sid');
        try {
            $r = Http::withBasicAuth($sid, (string) config('services.twilio.auth_token'))->asForm()->acceptJson()
                ->timeout((int) config('services.twilio.timeout', 20))->connectTimeout(10)
                ->post(self::BASE.'/Accounts/'.rawurlencode($sid).'/Messages.json', array_filter(['To' => $to, 'Body' => $body,
                    'MessagingServiceSid' => $mg ?: null, 'From' => $mg ? null : (string) config('services.twilio.from')]));
        } catch (ConnectionException $e) {
            return ['ok' => false, 'id' => null, 'message' => 'No answer from Twilio ('.mb_substr($e->getMessage(), 0, 100).')'];
        }
        $d = (array) $r->json();

        return $r->successful() ? ['ok' => true, 'id' => $d['sid'] ?? null, 'message' => 'Accepted by Twilio ('.($d['status'] ?? 'queued').')']
            : ['ok' => false, 'id' => null, 'message' => 'Twilio: '.($d['message'] ?? 'HTTP '.$r->status()).(isset($d['code']) ? ' (code '.$d['code'].')' : '')];
    }

    /** Read-only: the account (Twilio accepts the keys, active or not) and the sending number or Messaging Service. */
    public function test(): array
    {
        $sid = (string) config('services.twilio.account_sid');
        if ($sid === '' || (string) config('services.twilio.auth_token') === '') {
            return ['tone' => 'bad', 'title' => 'Keys missing', 'detail' => 'Enter the account SID and the auth token.'];
        }
        try {
            $r = Http::withBasicAuth($sid, (string) config('services.twilio.auth_token'))->acceptJson()->timeout(15)->get(self::BASE.'/Accounts/'.rawurlencode($sid).'.json');
        } catch (ConnectionException $e) {
            return ['tone' => 'bad', 'title' => 'No answer', 'detail' => 'Twilio did not answer ('.mb_substr($e->getMessage(), 0, 100).').'];
        }
        if (! $r->successful()) {
            return ['tone' => 'bad', 'title' => $r->status() === 401 ? 'Keys not accepted' : 'Refused', 'detail' => 'Twilio: '.($r->json('message') ?? 'HTTP '.$r->status()).'.'];
        }
        $status = (string) $r->json('status');
        $sender = (string) config('services.twilio.messaging_service_sid') ?: (string) config('services.twilio.from');

        return ['tone' => $status === 'active' && $sender !== '' ? 'ok' : 'bad', 'title' => $status === 'active' ? 'Connected' : 'Account '.$status,
            'detail' => 'Twilio accepted the keys (account '.($r->json('friendly_name') ?: 'found').', '.$status.').'
                .($sender === '' ? ' Enter the sending number or a Messaging Service SID.' : ' Sends from '.$sender.'.')
                .(config('services.twilio.enabled') ? '' : ' Customer SMS are off.')];
    }
}

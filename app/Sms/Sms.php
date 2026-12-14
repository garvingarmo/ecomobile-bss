<?php

namespace App\Sms;

use App\Models\Line;

/**
 * Customer SMS (owner, Dec 14 2026): sent through Twilio. PWG lines may later go through PWG's own SMS request once
 * its specification is in (PWG's API document of 10/23/2023 has none). Numbers are sent as +1 and 10 digits.
 */
class Sms
{
    public function __construct(private Twilio $twilio) {}

    /** Whether any provider can send now. */
    public function available(?Line $line = null): bool
    {
        return $this->twilio->usable();
    }

    /** @return array{ok: bool, provider: string, id: ?string, message: string} */
    public function send(string $number, string $body, ?Line $line = null): array
    {
        $ten = substr(preg_replace('/\D/', '', $number), -10);
        if (strlen($ten) !== 10) {
            return ['ok' => false, 'provider' => '', 'id' => null, 'message' => 'Not a 10-digit US number'];
        }
        if (! $this->twilio->usable()) {
            return ['ok' => false, 'provider' => '', 'id' => null, 'message' => 'No SMS provider set up (Settings > Integrations > Twilio)'];
        }

        return ['provider' => 'twilio'] + $this->twilio->send('+1'.$ten, mb_substr($body, 0, 480));
    }
}

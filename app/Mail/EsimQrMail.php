<?php

namespace App\Mail;

use App\Models\Customer;
use App\Models\Line;
use BaconQrCode\Renderer\GDLibRenderer;
use BaconQrCode\Writer;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * The customer's eSIM QR, by email (staff: Customer profile > Lines > Send QR). The QR is a PNG in the email itself
 * (when the server has GD); the SM-DP+ address and activation code are always written out too, to enter by hand.
 * Customer-facing: EcoMobile only, no internal system names.
 */
class EsimQrMail extends Mailable
{
    public function __construct(public Customer $customer, public Line $line, public string $code) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your EcoMobile eSIM');
    }

    public function content(): Content
    {
        $parts = explode('$', $this->code);
        $png = null;
        if (extension_loaded('gd')) {
            try {
                $png = (new Writer(new GDLibRenderer(300, 2)))->writeString($this->code);
            } catch (\Throwable) {
                $png = null;
            }
        }

        return new Content(view: 'emails.esim-qr', with: ['name' => $this->customer->first_name, 'number' => $this->line->msisdn ? $this->line->number() : null,
            'png' => $png, 'smdp' => $parts[1] ?? null, 'matching' => $parts[2] ?? null, 'code' => $this->code]);
    }
}

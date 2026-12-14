<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** A customer notice or receipt in the EcoMobile look (App\Notices\Notices). Customer-facing: EcoMobile only. */
class NoticeMail extends Mailable
{
    /** @param  list<string>  $lines  paragraphs; @param  array<string, string>  $facts  label => value (a receipt) */
    public function __construct(public string $subjectLine, public string $heading, public array $lines, public array $facts = [], public ?string $name = null) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectLine);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.notice', with: ['heading' => $this->heading, 'paragraphs' => $this->lines, 'facts' => $this->facts, 'name' => $this->name]);
    }
}

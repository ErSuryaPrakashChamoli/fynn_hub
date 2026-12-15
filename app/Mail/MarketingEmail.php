<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;

/**
 * A campaign email. The body is the template filled in for the person, as
 * plain text: the views escape it. A marketing email carries a one-click
 * unsubscribe link (RFC 8058 headers and a footer link).
 */
class MarketingEmail extends Mailable
{
    public function __construct(
        public string $subjectLine,
        public string $body,
        public string $senderName,
        public ?string $unsubscribeUrl = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address((string) config('mail.from.address'), $this->senderName),
            subject: $this->subjectLine,
        );
    }

    public function headers(): Headers
    {
        return new Headers(text: $this->unsubscribeUrl === null ? [] : [
            'List-Unsubscribe' => '<'.$this->unsubscribeUrl.'>',
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
        ]);
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.marketing',
            text: 'mail.marketing-text',
        );
    }
}

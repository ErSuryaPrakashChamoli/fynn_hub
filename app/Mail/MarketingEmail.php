<?php

namespace App\Mail;

use App\Services\Marketing\LinkTracker;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Support\HtmlString;

/**
 * A campaign email. The body is the template filled in for the person, as
 * plain text: the views escape it, and the HTML view turns written links
 * into links (through FynnHub's tracked address when one is given; the
 * text view keeps the address as written). A marketing email carries a
 * one-click unsubscribe link (RFC 8058 headers and a footer link).
 */
class MarketingEmail extends Mailable
{
    /**
     * @param  array<string, string>  $links  each link in the body => the address to send it through
     */
    public function __construct(
        public string $subjectLine,
        public string $body,
        public string $senderName,
        public ?string $unsubscribeUrl = null,
        public array $links = [],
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
            with: ['paragraphs' => $this->paragraphs()],
        );
    }

    /**
     * The body's paragraphs as escaped HTML, with its links made links.
     *
     * @return list<HtmlString>
     */
    public function paragraphs(): array
    {
        return array_map(
            fn (string $paragraph): HtmlString => new HtmlString(collect(LinkTracker::segments($paragraph))
                ->map(fn (array $segment): string => $segment['url'] === null
                    ? nl2br(e($segment['text']))
                    : '<a href="'.e($this->links[$segment['url']] ?? $segment['url']).'" style="color:#2563eb;">'.e($segment['text']).'</a>')
                ->implode('')),
            preg_split('/\R{2,}/', trim($this->body)) ?: [],
        );
    }
}

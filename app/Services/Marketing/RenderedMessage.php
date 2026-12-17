<?php

namespace App\Services\Marketing;

use App\Services\Marketing\Sms\DltMessage;

/**
 * A template filled in for one person: plain text, escaped by the channel
 * that sends it; an SMS also carries the DLT registration it was checked
 * against.
 */
final readonly class RenderedMessage
{
    /**
     * @param  array<string, string>  $links  each link in the body => the address to send it through
     */
    public function __construct(
        public ?string $subject,
        public string $body,
        public ?string $unsubscribeUrl = null,
        public array $links = [],
        public ?DltMessage $dlt = null,
    ) {}

    /**
     * @param  array<string, string>  $links
     */
    public function withLinks(array $links): self
    {
        return new self($this->subject, $this->body, $this->unsubscribeUrl, $links, $this->dlt);
    }

    public function withDlt(DltMessage $dlt): self
    {
        return new self($this->subject, $this->body, $this->unsubscribeUrl, $this->links, $dlt);
    }
}

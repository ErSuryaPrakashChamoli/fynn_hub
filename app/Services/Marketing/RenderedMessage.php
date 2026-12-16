<?php

namespace App\Services\Marketing;

/**
 * A template filled in for one person: plain text, escaped by the channel
 * that sends it.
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
    ) {}

    /**
     * @param  array<string, string>  $links
     */
    public function withLinks(array $links): self
    {
        return new self($this->subject, $this->body, $this->unsubscribeUrl, $links);
    }
}

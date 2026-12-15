<?php

namespace App\Services\Marketing;

/**
 * A template filled in for one person: plain text, escaped by the channel
 * that sends it.
 */
final readonly class RenderedMessage
{
    public function __construct(
        public ?string $subject,
        public string $body,
        public ?string $unsubscribeUrl = null,
    ) {}
}

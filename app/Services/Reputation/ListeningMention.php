<?php

namespace App\Services\Reputation;

use App\Enums\ReputationKind;
use Carbon\CarbonImmutable;

/**
 * A mention found by a listening provider, with the provider's own ID so
 * the same mention is recorded once.
 */
final readonly class ListeningMention
{
    public function __construct(
        public string $externalId,
        public string $body,
        public CarbonImmutable $publishedAt,
        public ?string $url = null,
        public ?string $authorName = null,
        public ?string $channel = null,
        public ?string $title = null,
    ) {}

    /**
     * @return array{kind: ReputationKind, external_id: string, body: string, published_at: string, url: ?string, author_name: ?string, channel: ?string, title: ?string}
     */
    public function toRecord(): array
    {
        return [
            'kind' => ReputationKind::Mention,
            'external_id' => $this->externalId,
            'body' => $this->body,
            'published_at' => $this->publishedAt->toIso8601String(),
            'url' => $this->url,
            'author_name' => $this->authorName,
            'channel' => $this->channel,
            'title' => $this->title,
        ];
    }
}

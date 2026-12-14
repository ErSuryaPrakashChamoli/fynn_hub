<?php

namespace App\Services\Social\Publishers;

/**
 * What happened when a post was sent: published (with the platform's id
 * and link), worth retrying (nothing was posted), failed for good, or
 * unconfirmed (it may have been posted; a person must check).
 */
final readonly class PublishResult
{
    public const Published = 'published';

    public const Retry = 'retry';

    public const Failed = 'failed';

    public const Unconfirmed = 'unconfirmed';

    public function __construct(
        public string $outcome,
        public ?string $externalId = null,
        public ?string $url = null,
        public ?string $error = null,
        public bool $accessProblem = false,
    ) {}

    public static function published(string $externalId, ?string $url): self
    {
        return new self(self::Published, $externalId, $url);
    }

    public static function retry(string $error): self
    {
        return new self(self::Retry, error: $error);
    }

    public static function failed(string $error, bool $accessProblem = false): self
    {
        return new self(self::Failed, error: $error, accessProblem: $accessProblem);
    }

    public static function unconfirmed(string $error): self
    {
        return new self(self::Unconfirmed, error: $error);
    }
}

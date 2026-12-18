<?php

namespace App\Services\Outbound;

/**
 * The outcome of one call to another system (LMS, website, Meta).
 * `status` is null when no HTTP response
 * was received (connection failure, timeout, not configured).
 * `isUnexpected` marks a 2xx that is not the answer the other system's API
 * documents, such as a web page; it counts as neither success nor refusal.
 */
final readonly class RemoteResponse
{
    /**
     * @param  array<string, mixed>|null  $json
     */
    public function __construct(
        public ?int $status,
        public ?array $json = null,
        public int $durationMs = 0,
        public ?string $error = null,
        public bool $isUnexpected = false,
    ) {}

    public function successful(): bool
    {
        return $this->status !== null && $this->status >= 200 && $this->status < 300 && ! $this->isUnexpected;
    }

    /**
     * Worth trying again later: no response, timeouts, throttling, server
     * errors, and authentication errors or unexpected answers (usually a
     * configuration problem that someone will fix, so the lead must not be
     * dropped).
     */
    public function isRetryable(): bool
    {
        return $this->status === null
            || $this->isUnexpected
            || in_array($this->status, [401, 403, 408, 425, 429], true)
            || $this->status >= 500;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return data_get($this->json, $key, $default);
    }
}

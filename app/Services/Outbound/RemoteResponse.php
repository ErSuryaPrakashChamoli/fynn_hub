<?php

namespace App\Services\Outbound;

/**
 * The outcome of one call to another system (LMS, website, Meta).
 * `status` is null when no HTTP response
 * was received (connection failure, timeout, not configured).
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
    ) {}

    public function successful(): bool
    {
        return $this->status !== null && $this->status >= 200 && $this->status < 300;
    }

    /**
     * Worth trying again later: no response, timeouts, throttling, server
     * errors, and authentication errors (usually a configuration problem
     * that someone will fix, so the lead must not be dropped).
     */
    public function isRetryable(): bool
    {
        return $this->status === null
            || in_array($this->status, [401, 403, 408, 425, 429], true)
            || $this->status >= 500;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return data_get($this->json, $key, $default);
    }
}

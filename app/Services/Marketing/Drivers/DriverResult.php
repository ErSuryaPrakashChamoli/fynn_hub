<?php

namespace App\Services\Marketing\Drivers;

/**
 * What the provider answered: sent (with its message ID), or failed, and
 * whether trying again could help. `optedOut` is set when the provider
 * refused because the person stopped this kind of message with it.
 */
final readonly class DriverResult
{
    public function __construct(
        public bool $sent,
        public ?string $providerMessageId = null,
        public ?string $error = null,
        public bool $retryable = false,
        public bool $optedOut = false,
    ) {}

    public static function sent(?string $providerMessageId = null): self
    {
        return new self(true, $providerMessageId);
    }

    public static function failed(string $error, bool $retryable, bool $optedOut = false): self
    {
        return new self(false, error: $error, retryable: $retryable, optedOut: $optedOut);
    }
}

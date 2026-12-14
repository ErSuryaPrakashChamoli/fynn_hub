<?php

namespace App\Services\Distribution;

final readonly class DistributionDecision
{
    private function __construct(
        public bool $eligible,
        public ?string $reason = null,
    ) {}

    public static function eligible(): self
    {
        return new self(true);
    }

    public static function notDistributable(string $reason): self
    {
        return new self(false, $reason);
    }
}

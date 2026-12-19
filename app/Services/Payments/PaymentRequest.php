<?php

namespace App\Services\Payments;

use Carbon\CarbonImmutable;

/**
 * A payment page to open. It names the plan, never a person.
 */
final readonly class PaymentRequest
{
    public function __construct(
        public string $reference,
        public int $amountMinor,
        public string $currency,
        public string $description,
        public string $returnUrl,
        public CarbonImmutable $expiresAt,
    ) {}
}

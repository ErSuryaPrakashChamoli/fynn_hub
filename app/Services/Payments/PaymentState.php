<?php

namespace App\Services\Payments;

use Carbon\CarbonImmutable;

/**
 * Where a payment page stands: still open, closed without a payment, or
 * paid, with what arrived.
 */
final readonly class PaymentState
{
    private function __construct(
        public bool $isPaid,
        public bool $isClosed,
        public ?string $paymentId = null,
        public int $amountMinor = 0,
        public ?string $currency = null,
        public ?string $method = null,
        public ?CarbonImmutable $paidAt = null,
    ) {}

    public static function open(): self
    {
        return new self(false, false);
    }

    public static function closed(): self
    {
        return new self(false, true);
    }

    public static function paid(string $paymentId, int $amountMinor, string $currency, ?string $method, ?CarbonImmutable $paidAt): self
    {
        return new self(true, false, $paymentId, $amountMinor, $currency, $method, $paidAt);
    }
}

<?php

namespace App\Services\Payments;

/**
 * A signed notification of the provider: the payment page to ask about, or
 * the payment that money was returned for, with the whole sum returned so
 * far. Neither when it is about something FLI does not follow.
 */
final readonly class PaymentEvent
{
    public function __construct(
        public string $id,
        public string $name,
        public ?string $checkoutId = null,
        public ?string $refundedPaymentId = null,
        public int $refundedMinor = 0,
    ) {}

    /**
     * What is kept in the inbox. The notification itself carries the
     * payer's contact details, which FLI does not need.
     *
     * @return array{event: string, checkout_id: ?string, refunded_payment_id: ?string, refunded_minor: int}
     */
    public function summary(): array
    {
        return ['event' => $this->name, 'checkout_id' => $this->checkoutId, 'refunded_payment_id' => $this->refundedPaymentId, 'refunded_minor' => $this->refundedMinor];
    }
}

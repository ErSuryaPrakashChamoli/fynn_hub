<?php

namespace App\Services\Payments;

use App\Enums\BillingInterval;
use App\Enums\Plan;
use App\Enums\SubscriptionPaymentPurpose;
use Carbon\CarbonImmutable;

/**
 * A plan an organization can pay for online now, and what it costs: the
 * price less the credit for what is left of the paid period, plus tax, in
 * minor units. `problems` says why it cannot be taken at the moment.
 */
final readonly class PlanOffer
{
    /**
     * @param  list<string>  $problems
     */
    public function __construct(
        public Plan $plan,
        public BillingInterval $interval,
        public SubscriptionPaymentPurpose $purpose,
        public string $currency,
        public int $price,
        public int $credit,
        public int $tax,
        public array $problems,
        public ?CarbonImmutable $replacesUntil = null,
    ) {}

    public function key(): string
    {
        return $this->plan->value.':'.$this->interval->value;
    }

    public function net(): int
    {
        return $this->price - $this->credit;
    }

    public function total(): int
    {
        return $this->net() + $this->tax;
    }
}

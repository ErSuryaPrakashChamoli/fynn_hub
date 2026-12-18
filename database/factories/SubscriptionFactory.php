<?php

namespace Database\Factories;

use App\Enums\BillingInterval;
use App\Enums\SubscriptionStatus;
use App\Models\Organization;
use App\Models\Subscription;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Subscription>
 */
class SubscriptionFactory extends Factory
{
    /**
     * Define the model's default state: active, paid monthly, the period
     * started today.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'status' => SubscriptionStatus::Active,
            'status_since' => now(),
            'billing_interval' => BillingInterval::Monthly,
            'current_period_start' => now(),
            'current_period_end' => now()->addMonthNoOverflow(),
        ];
    }
}

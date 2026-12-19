<?php

namespace Database\Factories;

use App\Enums\BillingInterval;
use App\Enums\Plan;
use App\Models\PlanPrice;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PlanPrice>
 */
class PlanPriceFactory extends Factory
{
    /**
     * Define the model's default state: the Business plan, paid monthly.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'plan' => Plan::Business,
            'billing_interval' => BillingInterval::Monthly,
            'currency' => 'INR',
            'amount' => 5000,
        ];
    }
}

<?php

namespace Database\Factories;

use App\Enums\BillingInterval;
use App\Enums\Plan;
use App\Enums\SubscriptionPaymentPurpose;
use App\Enums\SubscriptionPaymentStatus;
use App\Models\Organization;
use App\Models\SubscriptionPayment;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<SubscriptionPayment>
 */
class SubscriptionPaymentFactory extends Factory
{
    /**
     * Define the model's default state: an open payment page for a first
     * month of the Business plan.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $id = 'plink_'.Str::random(14);

        return [
            'organization_id' => Organization::factory()->plan(Plan::Trial),
            'purpose' => SubscriptionPaymentPurpose::Start,
            'plan' => Plan::Business,
            'billing_interval' => BillingInterval::Monthly,
            'currency' => 'INR',
            'price' => 5000,
            'credit' => 0,
            'tax' => 900,
            'amount' => 5900,
            'buyer' => ['name' => 'Customer Pvt Ltd', 'address' => '1 Market Road, Pune', 'tax_id' => null, 'state_code' => '27'],
            'status' => SubscriptionPaymentStatus::Open,
            'provider' => 'razorpay',
            'provider_checkout_id' => $id,
            'checkout_url' => 'https://rzp.io/i/'.Str::random(7),
            'expires_at' => now()->addDay(),
        ];
    }
}

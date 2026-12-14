<?php

namespace Database\Factories;

use App\Enums\DistributionStatus;
use App\Enums\LeadChannel;
use App\Models\Contact;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Services\Platform\WorkspaceManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Lead>
 */
class LeadFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'reference' => 'FH-'.now()->format('y').'-'.fake()->unique()->numerify('######'),
            'workspace_id' => fn (): int => app(WorkspaceManager::class)->defaultFor((int) TenantContext::id())->getKey(),
            'contact_id' => Contact::factory(),
            'lead_source_id' => LeadSource::factory(),
            'channel' => LeadChannel::PartnerApi,
            'customer_name' => fake()->name(),
            'city' => fake()->city(),
            'requested_amount' => fake()->numberBetween(50, 5000) * 1000,
            'distribution_status' => DistributionStatus::Pending,
            'submissions_count' => 1,
            'received_at' => now(),
            'last_submission_at' => now(),
        ];
    }

    public function delivered(): static
    {
        return $this->state(fn (array $attributes) => [
            'distribution_status' => DistributionStatus::Delivered,
            'lms_record_type' => 'ai_customer_record',
            'lms_record_id' => (string) fake()->unique()->numberBetween(1000, 999999),
            'lms_accepted_at' => now(),
        ]);
    }
}

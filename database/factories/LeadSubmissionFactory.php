<?php

namespace Database\Factories;

use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\LeadSubmission;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LeadSubmission>
 */
class LeadSubmissionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'lead_id' => Lead::factory(),
            'lead_source_id' => LeadSource::factory(),
            'external_id' => fake()->uuid(),
            'event' => 'lead.created',
            'is_duplicate' => false,
            'payload' => [],
            'received_at' => now(),
        ];
    }
}

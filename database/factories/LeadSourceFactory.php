<?php

namespace Database\Factories;

use App\Enums\LeadChannel;
use App\Enums\SourceDriver;
use App\Models\LeadSource;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LeadSource>
 */
class LeadSourceFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => fake()->unique()->slug(2, false),
            'name' => fake()->company(),
            'channel' => LeadChannel::PartnerApi,
            'driver' => SourceDriver::PartnerApiV1,
            'is_active' => true,
            'distribute_to_lms' => true,
            'settings' => null,
        ];
    }

    /**
     * The website source as seeded.
     */
    public function website(): static
    {
        return $this->state(fn (array $attributes) => [
            'code' => LeadSource::Website,
            'name' => 'FynnEdge Website',
            'channel' => LeadChannel::Website,
            'driver' => SourceDriver::WebsiteFynnOnV1,
            'settings' => ['distributable_form_types' => ['enquiry', 'credit_score_check', 'online_application', 'loan_application']],
        ]);
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes) => ['is_active' => false]);
    }
}

<?php

namespace Database\Factories;

use App\Enums\ExperimentStatus;
use App\Enums\WebsiteEventType;
use App\Models\Website;
use App\Models\WebsiteExperiment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WebsiteExperiment>
 */
class WebsiteExperimentFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'website_id' => Website::factory(),
            'key' => fake()->unique()->slug(2),
            'name' => 'Hero headline',
            'status' => ExperimentStatus::Draft,
            'variants' => [['key' => 'a', 'label' => 'Control', 'weight' => 50], ['key' => 'b', 'label' => 'New headline', 'weight' => 50]],
            'goal_event' => WebsiteEventType::FormSubmit,
            'goal_value' => 'apply',
        ];
    }

    public function running(): static
    {
        return $this->state(['status' => ExperimentStatus::Running])->afterCreating(function (WebsiteExperiment $experiment): void {
            $experiment->forceFill(['started_at' => now()])->save();
        });
    }
}

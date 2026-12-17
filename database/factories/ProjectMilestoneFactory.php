<?php

namespace Database\Factories;

use App\Models\Project;
use App\Models\ProjectMilestone;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProjectMilestone>
 */
class ProjectMilestoneFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'name' => 'Milestone '.fake()->unique()->numberBetween(1, 99999),
            'due_on' => now()->addWeeks(2)->toDateString(),
            'amount' => '50000.00',
        ];
    }

    public function completed(): static
    {
        return $this->state(fn (array $attributes): array => ['completed_at' => now()]);
    }
}

<?php

namespace Database\Factories;

use App\Enums\ProjectStatus;
use App\Models\Project;
use App\Models\Workspace;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Project>
 */
class ProjectFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'workspace_id' => Workspace::factory(),
            'name' => 'Website rebuild '.fake()->unique()->numberBetween(1, 99999),
            'status' => ProjectStatus::Active,
            'starts_on' => now()->subWeek()->toDateString(),
            'due_on' => now()->addMonth()->toDateString(),
        ];
    }

    public function status(ProjectStatus $status): static
    {
        return $this->state(fn (array $attributes): array => ['status' => $status]);
    }
}

<?php

namespace Database\Factories;

use App\Enums\TaskStatus;
use App\Models\Project;
use App\Models\ProjectTask;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProjectTask>
 */
class ProjectTaskFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'title' => 'Task '.fake()->unique()->numberBetween(1, 99999),
            'status' => TaskStatus::ToDo,
            'due_on' => now()->addWeek()->toDateString(),
            'estimated_hours' => '4.00',
        ];
    }

    public function status(TaskStatus $status): static
    {
        return $this->state(fn (array $attributes): array => ['status' => $status, 'completed_at' => $status === TaskStatus::Done ? now() : null]);
    }
}

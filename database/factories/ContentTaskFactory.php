<?php

namespace Database\Factories;

use App\Enums\ContentTaskKind;
use App\Enums\TaskStatus;
use App\Models\ContentItem;
use App\Models\ContentTask;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ContentTask>
 */
class ContentTaskFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'content_item_id' => ContentItem::factory(),
            'kind' => fake()->randomElement(ContentTaskKind::cases()),
            'status' => TaskStatus::ToDo,
            'due_on' => now()->addDays(3)->toDateString(),
        ];
    }

    public function status(TaskStatus $status): static
    {
        return $this->state(fn (array $attributes): array => ['status' => $status, 'completed_at' => $status === TaskStatus::Done ? now() : null]);
    }
}

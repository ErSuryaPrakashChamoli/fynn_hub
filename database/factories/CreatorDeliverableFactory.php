<?php

namespace Database\Factories;

use App\Enums\ContentFormat;
use App\Enums\CreatorDeliverableStatus;
use App\Enums\CreatorPlatform;
use App\Models\CreatorCollaboration;
use App\Models\CreatorDeliverable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CreatorDeliverable>
 */
class CreatorDeliverableFactory extends Factory
{
    /**
     * A planned Instagram reel.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'creator_collaboration_id' => CreatorCollaboration::factory()->contracted(),
            'workspace_id' => fn (array $attributes): int => CreatorCollaboration::query()->findOrFail($attributes['creator_collaboration_id'])->workspace_id,
            'platform' => CreatorPlatform::Instagram,
            'format' => ContentFormat::Reel,
            'title' => 'Reel: how a gold loan works',
            'due_on' => now()->addWeek()->toDateString(),
            'status' => CreatorDeliverableStatus::Planned,
        ];
    }

    /**
     * Published with a link, with the creator's own figures when given.
     *
     * @param  array<string, int>  $reported
     */
    public function published(array $reported = []): static
    {
        return $this->state([
            'status' => CreatorDeliverableStatus::Published,
            'published_url' => 'https://www.instagram.com/reel/'.fake()->bothify('??##??##').'/',
            'published_on' => now()->subDays(2)->toDateString(),
            ...collect($reported)->mapWithKeys(fn (int $value, string $metric): array => ['reported_'.$metric => $value])->all(),
            ...($reported === [] ? [] : ['reported_at' => now()]),
        ]);
    }
}

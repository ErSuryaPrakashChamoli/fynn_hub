<?php

namespace Database\Factories;

use App\Enums\InsightSource;
use App\Models\Publication;
use App\Models\PublicationInsight;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PublicationInsight>
 */
class PublicationInsightFactory extends Factory
{
    /**
     * Figures of a post published yesterday, entered today from the
     * platform's insights.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'publication_id' => fn (): int => Publication::factory()->published()->create()->getKey(),
            'workspace_id' => fn (array $attributes): int => Publication::query()->findOrFail($attributes['publication_id'])->workspace_id,
            'as_of' => now()->toDateString(),
            'source' => InsightSource::Entered,
            'reach' => 4000,
            'views' => 5200,
            'likes' => 180,
            'comments' => 12,
            'shares' => 9,
            'saves' => 20,
        ];
    }
}

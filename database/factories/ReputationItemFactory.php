<?php

namespace Database\Factories;

use App\Enums\ReputationKind;
use App\Enums\ReputationStatus;
use App\Enums\Sentiment;
use App\Models\ReputationItem;
use App\Models\ReputationSource;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReputationItem>
 */
class ReputationItemFactory extends Factory
{
    /**
     * A two-star review that needs a response within a day.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'reputation_source_id' => ReputationSource::factory(),
            'workspace_id' => fn (array $attributes): int => ReputationSource::query()->findOrFail($attributes['reputation_source_id'])->workspace_id,
            'kind' => ReputationKind::Review,
            'fingerprint' => hash('sha256', fake()->unique()->uuid()),
            'author_name' => fake()->name(),
            'rating' => 2,
            'body' => 'The loan took three weeks and nobody called back.',
            'published_at' => now()->subHours(3),
            'sentiment' => Sentiment::Negative,
            'sentiment_source' => ReputationItem::SentimentFromRating,
            'status' => ReputationStatus::New,
            'response_due_at' => now()->addHours(21),
        ];
    }
}

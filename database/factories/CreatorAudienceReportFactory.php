<?php

namespace Database\Factories;

use App\Enums\CreatorAudienceSource;
use App\Models\Creator;
use App\Models\CreatorAudienceReport;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CreatorAudienceReport>
 */
class CreatorAudienceReportFactory extends Factory
{
    /**
     * The audience of a new creator's main profile as the creator told it
     * a week ago.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'creator_id' => Creator::factory(),
            'platform' => fn (array $attributes) => Creator::query()->findOrFail($attributes['creator_id'])->platform,
            'handle' => fn (array $attributes) => Creator::query()->findOrFail($attributes['creator_id'])->handle,
            'as_of' => now()->subWeek()->toDateString(),
            'source' => CreatorAudienceSource::CreatorReported,
            'followers' => 48000,
            'female_percent' => 55,
            'male_percent' => 44,
        ];
    }
}

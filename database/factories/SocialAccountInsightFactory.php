<?php

namespace Database\Factories;

use App\Enums\InsightSource;
use App\Models\SocialAccount;
use App\Models\SocialAccountInsight;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SocialAccountInsight>
 */
class SocialAccountInsightFactory extends Factory
{
    /**
     * Followers of an account, entered today from the platform's insights.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'social_account_id' => fn (): int => SocialAccount::factory()->create()->getKey(),
            'workspace_id' => fn (array $attributes): int => SocialAccount::query()->findOrFail($attributes['social_account_id'])->workspace_id,
            'as_of' => now()->toDateString(),
            'source' => InsightSource::Entered,
            'followers' => 12500,
        ];
    }
}

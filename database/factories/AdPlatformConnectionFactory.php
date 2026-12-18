<?php

namespace Database\Factories;

use App\Enums\AdPlatform;
use App\Models\AdPlatformConnection;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AdPlatformConnection>
 */
class AdPlatformConnectionFactory extends Factory
{
    /**
     * A connected LinkedIn member with the reading access FLI asks for and
     * LinkedIn's 60-day access token, without a refresh token (LinkedIn
     * gives those only to its marketing partners).
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'platform' => AdPlatform::LinkedIn,
            'external_user' => 'urn:li:person:'.fake()->unique()->regexify('[A-Za-z0-9]{10}'),
            'name' => fake()->name(),
            'scopes' => ['r_ads', 'r_ads_reporting'],
            'access_token' => 'AQV'.fake()->regexify('[A-Za-z0-9_-]{120}'),
            'access_token_expires_at' => now()->addDays(50),
            'is_active' => true,
        ];
    }

    /**
     * It can be renewed with a refresh token (LinkedIn's marketing
     * partners, Microsoft).
     */
    public function refreshable(): static
    {
        return $this->state(fn (): array => ['refresh_token' => 'AQX'.fake()->regexify('[A-Za-z0-9_-]{120}'), 'refresh_token_expires_at' => now()->addDays(300)]);
    }

    /**
     * A connected Microsoft Advertising user: an access token for about an
     * hour and a refresh token Microsoft replaces at each renewal.
     */
    public function microsoft(): static
    {
        return $this->state(fn (): array => [
            'platform' => AdPlatform::Microsoft,
            'external_user' => (string) fake()->unique()->numberBetween(100000000, 999999999),
            'scopes' => ['openid', 'offline_access', 'https://ads.microsoft.com/msads.manage'],
            'access_token' => 'EwB'.fake()->regexify('[A-Za-z0-9_-]{120}'),
            'access_token_expires_at' => now()->addHour(),
            'refresh_token' => 'M.C5'.fake()->regexify('[A-Za-z0-9_-]{120}'),
            'refresh_token_expires_at' => null,
        ]);
    }

    public function inactive(): static
    {
        return $this->state(fn (): array => ['is_active' => false, 'access_token' => null, 'access_token_expires_at' => null, 'refresh_token' => null, 'refresh_token_expires_at' => null]);
    }
}

<?php

namespace Database\Factories;

use App\Models\GoogleAnalyticsDay;
use App\Models\Website;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GoogleAnalyticsDay>
 */
class GoogleAnalyticsDayFactory extends Factory
{
    /**
     * Yesterday's organic Google visits to a website.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'website_id' => Website::factory(),
            'date' => now()->subDay()->toDateString(),
            'channel_group' => 'Organic Search',
            'source' => 'google',
            'medium' => 'organic',
            'dimensions_hash' => fn (array $attributes): string => GoogleAnalyticsDay::hashOf((string) $attributes['channel_group'], (string) $attributes['source'], (string) $attributes['medium']),
            'sessions' => 120,
            'new_users' => 80,
            'page_views' => 300,
            'engaged_sessions' => 70,
            'key_events' => 6,
        ];
    }
}

<?php

namespace Database\Factories;

use App\Models\SearchConsoleDay;
use App\Models\SeoProject;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SearchConsoleDay>
 */
class SearchConsoleDayFactory extends Factory
{
    /**
     * A project's Google Search totals three days ago, the latest day
     * Search Console usually has.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'seo_project_id' => SeoProject::factory(),
            'date' => now()->subDays(3)->toDateString(),
            'clicks' => 40,
            'impressions' => 1000,
            'position' => 12.5,
        ];
    }
}

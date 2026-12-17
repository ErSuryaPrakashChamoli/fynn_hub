<?php

namespace Database\Factories;

use App\Enums\SearchConsoleDimension;
use App\Models\SearchConsoleRow;
use App\Models\SeoProject;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SearchConsoleRow>
 */
class SearchConsoleRowFactory extends Factory
{
    /**
     * A search query of a project three days ago.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $query = fake()->unique()->words(3, true);

        return [
            'seo_project_id' => SeoProject::factory(),
            'date' => now()->subDays(3)->toDateString(),
            'dimension' => SearchConsoleDimension::Query,
            'value' => $query,
            'value_hash' => fn (array $attributes): string => SearchConsoleRow::hashOf((string) $attributes['value']),
            'clicks' => 10,
            'impressions' => 200,
            'position' => 8.4,
        ];
    }
}

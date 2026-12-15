<?php

namespace Database\Factories;

use App\Enums\SeoDevice;
use App\Models\SeoKeyword;
use App\Models\SeoProject;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SeoKeyword>
 */
class SeoKeywordFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'seo_project_id' => SeoProject::factory(),
            'keyword' => fake()->unique()->words(3, true),
            'location' => '',
            'device' => SeoDevice::Desktop,
            'is_active' => true,
        ];
    }
}

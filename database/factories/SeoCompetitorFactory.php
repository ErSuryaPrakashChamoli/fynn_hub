<?php

namespace Database\Factories;

use App\Models\SeoCompetitor;
use App\Models\SeoProject;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SeoCompetitor>
 */
class SeoCompetitorFactory extends Factory
{
    /**
     * A competing site of a new project.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'seo_project_id' => SeoProject::factory(),
            'workspace_id' => fn (array $attributes): int => SeoProject::query()->findOrFail($attributes['seo_project_id'])->workspace_id,
            'domain' => fake()->unique()->domainName(),
        ];
    }
}

<?php

namespace Database\Factories;

use App\Enums\PageSpeedStrategy;
use App\Enums\SeoSpeedCheckStatus;
use App\Models\SeoProject;
use App\Models\SeoSpeedCheck;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SeoSpeedCheck>
 */
class SeoSpeedCheckFactory extends Factory
{
    /**
     * A mobile check of a new project's home page that Google ran an hour
     * ago, with lab figures only.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'seo_project_id' => SeoProject::factory(),
            'workspace_id' => fn (array $attributes): int => SeoProject::query()->findOrFail($attributes['seo_project_id'])->workspace_id,
            'url' => fn (array $attributes): string => SeoProject::query()->findOrFail($attributes['seo_project_id'])->start_url,
            'strategy' => PageSpeedStrategy::Mobile,
            'status' => SeoSpeedCheckStatus::Completed,
            'performance_score' => 72,
            'lab_lcp_ms' => 3100,
            'lab_cls' => 0.05,
            'lab_tbt_ms' => 280,
            'lab_fcp_ms' => 1800,
            'lab_speed_index_ms' => 3900,
            'checked_at' => now()->subHour(),
        ];
    }
}

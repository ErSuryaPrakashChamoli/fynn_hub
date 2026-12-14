<?php

namespace Database\Factories;

use App\Models\Brand;
use App\Services\Platform\WorkspaceManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Brand>
 */
class BrandFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'workspace_id' => fn (): int => app(WorkspaceManager::class)->defaultFor((int) TenantContext::id())->getKey(),
            'name' => fake()->unique()->company(),
            'tone_of_voice' => 'Warm, plain and confident.',
            'colors' => [['name' => 'Primary', 'hex' => '#0F766E']],
            'fonts' => ['Inter'],
        ];
    }
}

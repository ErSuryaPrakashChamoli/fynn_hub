<?php

namespace Database\Factories;

use App\Enums\ReputationPlatform;
use App\Models\ReputationSource;
use App\Services\Platform\WorkspaceManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReputationSource>
 */
class ReputationSourceFactory extends Factory
{
    /**
     * The default workspace's Google Business Profile.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'workspace_id' => fn (): int => app(WorkspaceManager::class)->defaultFor((int) TenantContext::id())->getKey(),
            'platform' => ReputationPlatform::Google,
            'name' => 'Pune branch '.fake()->unique()->numberBetween(1, 99999),
            'url' => 'https://g.page/acme-pune',
            'is_active' => true,
        ];
    }
}

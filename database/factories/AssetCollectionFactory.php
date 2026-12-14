<?php

namespace Database\Factories;

use App\Models\AssetCollection;
use App\Services\Platform\WorkspaceManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AssetCollection>
 */
class AssetCollectionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'workspace_id' => fn (): int => app(WorkspaceManager::class)->defaultFor((int) TenantContext::id())->getKey(),
            'name' => 'Diwali campaign '.fake()->unique()->numberBetween(1, 99999),
        ];
    }
}

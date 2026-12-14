<?php

namespace Database\Factories;

use App\Enums\AdDataSource;
use App\Enums\AdPlatform;
use App\Models\AdAccount;
use App\Services\Platform\WorkspaceManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AdAccount>
 */
class AdAccountFactory extends Factory
{
    /**
     * A Meta ad account of the default workspace, fed by spreadsheet imports.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'workspace_id' => fn (): int => app(WorkspaceManager::class)->defaultFor((int) TenantContext::id())->getKey(),
            'platform' => AdPlatform::Meta,
            'name' => 'Acme Ads',
            'external_id' => 'act_'.fake()->unique()->numerify('##########'),
            'currency' => 'INR',
            'source' => AdDataSource::Import,
            'is_active' => true,
        ];
    }
}

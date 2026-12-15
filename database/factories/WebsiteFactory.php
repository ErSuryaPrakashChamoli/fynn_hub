<?php

namespace Database\Factories;

use App\Models\Website;
use App\Services\Platform\WorkspaceManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Website>
 */
class WebsiteFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'workspace_id' => fn (): int => app(WorkspaceManager::class)->defaultFor((int) TenantContext::id())->getKey(),
            'name' => 'Acme website',
            'domain' => fake()->unique()->domainName(),
            'site_key' => fn (): string => Website::newSiteKey(),
            'is_active' => true,
        ];
    }
}

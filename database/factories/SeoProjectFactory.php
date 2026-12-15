<?php

namespace Database\Factories;

use App\Models\SeoProject;
use App\Services\Platform\WorkspaceManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SeoProject>
 */
class SeoProjectFactory extends Factory
{
    /**
     * A client website of the default workspace.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $domain = fake()->unique()->domainName();

        return [
            'workspace_id' => fn (): int => app(WorkspaceManager::class)->defaultFor((int) TenantContext::id())->getKey(),
            'name' => 'Acme website',
            'domain' => $domain,
            'start_url' => 'https://'.$domain.'/',
            'is_active' => true,
        ];
    }
}

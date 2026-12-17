<?php

namespace Database\Factories;

use App\Models\GoogleConnection;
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

    /**
     * Its search figures are imported from a Search Console property
     * through a connected Google account.
     */
    public function searchConsole(?GoogleConnection $connection = null, ?string $site = null): static
    {
        return $this->state(fn (array $attributes): array => [
            'google_connection_id' => $connection ?? GoogleConnection::factory(),
            'search_console_site' => $site ?? 'sc-domain:'.$attributes['domain'],
        ]);
    }

    /**
     * Its keywords are looked up daily by the rank-check provider.
     */
    public function checksRankings(string $location = 'India', string $language = 'en'): static
    {
        return $this->state(fn (): array => ['rank_location' => $location, 'rank_language' => $language]);
    }
}

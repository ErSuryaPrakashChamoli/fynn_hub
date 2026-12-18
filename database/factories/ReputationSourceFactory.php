<?php

namespace Database\Factories;

use App\Enums\ReputationPlatform;
use App\Models\GoogleConnection;
use App\Models\MetaPage;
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

    /**
     * Its reviews are read from a Google Business Profile location through
     * a connected Google account.
     */
    public function googleBusiness(?GoogleConnection $connection = null, string $location = 'accounts/111111111111111111111/locations/2222222222222222222'): static
    {
        return $this->state(fn (): array => [
            'platform' => ReputationPlatform::Google,
            'google_connection_id' => $connection ?? GoogleConnection::factory(),
            'gbp_location' => $location,
            'gbp_location_title' => 'Acme Lending, Pune',
        ]);
    }

    /**
     * Its comments and mentions are read through a connected Meta Page of
     * the same client.
     */
    public function metaComments(MetaPage $page, ReputationPlatform $platform = ReputationPlatform::Facebook): static
    {
        return $this->state(fn (): array => [
            'workspace_id' => $page->workspace_id,
            'platform' => $platform,
            'meta_page_id' => $page->getKey(),
        ]);
    }
}

<?php

namespace Database\Factories;

use App\Models\GoogleConnection;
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

    /**
     * Its figures are imported from a GA4 property through a connected
     * Google account.
     */
    public function googleAnalytics(?GoogleConnection $connection = null, string $propertyId = '345678901'): static
    {
        return $this->state(fn (): array => [
            'google_connection_id' => $connection ?? GoogleConnection::factory(),
            'ga4_property_id' => $propertyId,
            'ga4_property_name' => 'Acme – GA4',
        ]);
    }
}

<?php

namespace Database\Factories;

use App\Enums\ConversionPlatform;
use App\Enums\ConversionStage;
use App\Models\ConversionDestination;
use App\Models\GoogleConnection;
use App\Services\Platform\WorkspaceManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ConversionDestination>
 */
class ConversionDestinationFactory extends Factory
{
    /**
     * An active GA4 property of the default workspace sending every stage
     * under GA4's recommended lead events, without values.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'workspace_id' => fn (): int => app(WorkspaceManager::class)->defaultFor((int) TenantContext::id())->getKey(),
            'platform' => ConversionPlatform::Ga4,
            'account_id' => 'G-'.fake()->regexify('[A-Z0-9]{10}'),
            'secret' => fake()->regexify('[A-Za-z0-9_-]{22}'),
            'stages' => ConversionPlatform::Ga4->defaultStages(),
            'send_values' => false,
            'is_active' => true,
        ];
    }

    /**
     * A GA4 property, as by default.
     */
    public function ga4(): static
    {
        return $this->state(fn (): array => [
            'platform' => ConversionPlatform::Ga4,
            'stages' => ConversionPlatform::Ga4->defaultStages(),
        ]);
    }

    /**
     * A Meta dataset with an access token, sending Meta's default stage names.
     */
    public function meta(): static
    {
        return $this->state(fn (): array => [
            'platform' => ConversionPlatform::Meta,
            'account_id' => (string) fake()->numberBetween(100000000000000, 999999999999999),
            'secret' => 'EAAG'.fake()->regexify('[A-Za-z0-9]{40}'),
            'stages' => ConversionPlatform::Meta->defaultStages(),
        ]);
    }

    /**
     * A Google Ads account reporting through a connected Google account,
     * each stage to its own conversion action.
     */
    public function googleAds(): static
    {
        return $this->state(fn (): array => [
            'platform' => ConversionPlatform::GoogleAds,
            'account_id' => (string) fake()->numberBetween(1000000000, 9999999999),
            'secret' => null,
            'google_connection_id' => GoogleConnection::factory(),
            'stages' => [
                ConversionStage::Qualified->value => '6543210001',
                ConversionStage::Approved->value => '6543210002',
                ConversionStage::Disbursed->value => '6543210003',
            ],
        ]);
    }

    public function inactive(): static
    {
        return $this->state(fn (): array => ['is_active' => false]);
    }

    public function withValues(): static
    {
        return $this->state(fn (): array => ['send_values' => true]);
    }
}

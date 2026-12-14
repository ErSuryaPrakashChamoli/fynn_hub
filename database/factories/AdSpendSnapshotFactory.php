<?php

namespace Database\Factories;

use App\Enums\AdDataSource;
use App\Models\AdAccount;
use App\Models\AdSpendSnapshot;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AdSpendSnapshot>
 */
class AdSpendSnapshotFactory extends Factory
{
    /**
     * Yesterday's spend of one campaign.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'ad_account_id' => AdAccount::factory(),
            'workspace_id' => fn (array $attributes): int => AdAccount::query()->findOrFail($attributes['ad_account_id'])->workspace_id,
            'date' => today()->subDay(),
            'campaign_key' => fn (array $attributes): string => AdSpendSnapshot::campaignKey($attributes['campaign_id'] ?? null, $attributes['campaign_name'] ?? null) ?? '120000001',
            'campaign_id' => '120000001',
            'campaign_name' => 'Home loan leads',
            'spend' => 1000,
            'impressions' => 20000,
            'clicks' => 400,
            'reported_leads' => 10,
            'currency' => 'INR',
            'source' => AdDataSource::Import,
            'fetched_at' => now(),
        ];
    }
}

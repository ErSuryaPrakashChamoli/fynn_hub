<?php

namespace Database\Factories;

use App\Models\MarketingCampaign;
use App\Services\Platform\WorkspaceManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MarketingCampaign>
 */
class MarketingCampaignFactory extends Factory
{
    /**
     * A campaign of the default workspace that started a month ago, in
     * rupees, worth ₹2,000 per disbursed loan.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'workspace_id' => fn (): int => app(WorkspaceManager::class)->defaultFor((int) TenantContext::id())->getKey(),
            'name' => fake()->unique()->words(3, true),
            'starts_on' => today()->subMonth(),
            'currency' => 'INR',
            'budget' => '100000.00',
            'outcome_value_fixed' => '2000.00',
        ];
    }
}

<?php

namespace Database\Factories;

use App\Enums\CreatorCampaignStatus;
use App\Models\CreatorCampaign;
use App\Services\Platform\WorkspaceManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CreatorCampaign>
 */
class CreatorCampaignFactory extends Factory
{
    /**
     * A live campaign of the default workspace, in rupees.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'workspace_id' => fn (): int => app(WorkspaceManager::class)->defaultFor((int) TenantContext::id())->getKey(),
            'name' => 'Festive loan offers',
            'status' => CreatorCampaignStatus::Live,
            'budget' => '200000.00',
            'currency' => 'INR',
            'tracking_code' => fake()->unique()->slug(2),
            'landing_url' => 'https://www.example.com/loans',
        ];
    }
}

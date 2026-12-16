<?php

namespace Database\Factories;

use App\Enums\CreatorCollaborationStatus;
use App\Models\Creator;
use App\Models\CreatorCampaign;
use App\Models\CreatorCollaboration;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CreatorCollaboration>
 */
class CreatorCollaborationFactory extends Factory
{
    /**
     * A shortlisted creator in a new campaign.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'creator_campaign_id' => CreatorCampaign::factory(),
            'workspace_id' => fn (array $attributes): int => CreatorCampaign::query()->findOrFail($attributes['creator_campaign_id'])->workspace_id,
            'creator_id' => Creator::factory(),
            'status' => CreatorCollaborationStatus::Shortlisted,
            'tracking_code' => fake()->unique()->slug(1),
        ];
    }

    /**
     * Signed for the given fee.
     */
    public function contracted(string $fee = '30000.00'): static
    {
        return $this->state([
            'status' => CreatorCollaborationStatus::Contracted,
            'fee' => $fee,
            'signed_on' => now()->subWeek()->toDateString(),
        ]);
    }
}

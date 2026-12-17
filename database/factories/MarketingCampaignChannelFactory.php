<?php

namespace Database\Factories;

use App\Enums\MarketingChannelKind;
use App\Models\MarketingCampaign;
use App\Models\MarketingCampaignChannel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MarketingCampaignChannel>
 */
class MarketingCampaignChannelFactory extends Factory
{
    /**
     * A UTM campaign value of a new campaign. Ad, message, creator and
     * content channels are linked through CrossChannelCampaigns, which
     * fills their keys and labels.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $value = fake()->unique()->slug(2);

        return [
            'marketing_campaign_id' => MarketingCampaign::factory(),
            'workspace_id' => fn (array $attributes): int => MarketingCampaign::query()->findOrFail($attributes['marketing_campaign_id'])->workspace_id,
            'kind' => MarketingChannelKind::Utm,
            'link_key' => 'utm:'.$value,
            'label' => $value,
            'utm_campaign' => $value,
        ];
    }
}

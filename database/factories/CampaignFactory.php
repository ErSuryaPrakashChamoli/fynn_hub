<?php

namespace Database\Factories;

use App\Enums\CampaignStatus;
use App\Enums\MessageChannel;
use App\Enums\MessagePurpose;
use App\Models\AudienceSegment;
use App\Models\Campaign;
use App\Models\MessageTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Campaign>
 */
class CampaignFactory extends Factory
{
    /**
     * Define the model's default state: a marketing email draft.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'message_template_id' => MessageTemplate::factory(),
            'audience_segment_id' => AudienceSegment::factory(),
            'workspace_id' => fn (array $attributes): int => MessageTemplate::query()->whereKey($attributes['message_template_id'])->value('workspace_id'),
            'name' => 'December home loan offer',
            'channel' => MessageChannel::Email,
            'purpose' => MessagePurpose::Marketing,
            'status' => CampaignStatus::Draft,
        ];
    }
}

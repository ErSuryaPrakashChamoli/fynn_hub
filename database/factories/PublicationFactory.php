<?php

namespace Database\Factories;

use App\Enums\ContentStage;
use App\Enums\PublicationMode;
use App\Enums\PublicationStatus;
use App\Models\ContentItem;
use App\Models\Publication;
use App\Models\SocialAccount;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Publication>
 */
class PublicationFactory extends Factory
{
    /**
     * A post by hand of approved content, due now.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'content_item_id' => fn (): int => ContentItem::factory()->stage(ContentStage::Approved)->create(['current_version' => 1, 'body' => 'Rates from 8.35%'])->getKey(),
            'workspace_id' => fn (array $attributes): int => ContentItem::query()->findOrFail($attributes['content_item_id'])->workspace_id,
            'social_account_id' => fn (array $attributes): int => SocialAccount::factory()->create(['workspace_id' => $attributes['workspace_id']])->getKey(),
            'content_version' => 1,
            'mode' => PublicationMode::Manual,
            'status' => PublicationStatus::Scheduled,
            'scheduled_for' => now(),
            'payload' => ['text' => 'Rates from 8.35%', 'asset_ids' => [], 'link_url' => null],
            'idempotency_key' => (string) Str::uuid(),
        ];
    }

    /**
     * Posted, by hand, at the given time (yesterday by default).
     */
    public function published(?DateTimeInterface $at = null): static
    {
        return $this->state(fn (): array => [
            'status' => PublicationStatus::Published,
            'scheduled_for' => $at ?? now()->subDay(),
            'published_at' => $at ?? now()->subDay(),
            'external_url' => 'https://www.instagram.com/p/'.Str::random(11).'/',
        ]);
    }
}

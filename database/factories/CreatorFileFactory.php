<?php

namespace Database\Factories;

use App\Enums\AssetScanStatus;
use App\Enums\CreatorDraftReview;
use App\Enums\CreatorFileKind;
use App\Models\CreatorDeliverable;
use App\Models\CreatorFile;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CreatorFile>
 */
class CreatorFileFactory extends Factory
{
    /**
     * The first draft of a new piece of creator content, clean and waiting
     * for review. The file itself is not written.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'kind' => CreatorFileKind::Draft,
            'creator_deliverable_id' => CreatorDeliverable::factory(),
            'workspace_id' => fn (array $attributes): ?int => CreatorDeliverable::query()->find($attributes['creator_deliverable_id'])?->workspace_id,
            'version' => 1,
            'disk' => 'local',
            'path' => fn (): string => 'creator-files/test/'.fake()->uuid().'.mp4',
            'file_name' => 'draft.mp4',
            'mime_type' => 'video/mp4',
            'size' => 1024,
            'sha256' => str_repeat('a', 64),
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (CreatorFile $file): void {
            $file->forceFill([
                'scan_status' => $file->scan_status ?? AssetScanStatus::Clean,
                'review_status' => $file->review_status ?? ($file->kind === CreatorFileKind::Draft ? CreatorDraftReview::Pending : null),
            ]);
        });
    }
}

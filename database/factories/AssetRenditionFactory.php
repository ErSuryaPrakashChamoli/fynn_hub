<?php

namespace Database\Factories;

use App\Enums\RenditionKind;
use App\Enums\RenditionStatus;
use App\Models\AssetRendition;
use App\Models\AssetVersion;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<AssetRendition>
 */
class AssetRenditionFactory extends Factory
{
    /**
     * A ready vertical version of a clean video.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'asset_version_id' => AssetVersion::factory()->state(['mime_type' => 'video/mp4', 'original_name' => 'launch.mp4', 'duration_ms' => 12_500]),
            'kind' => RenditionKind::Vertical,
            'status' => RenditionStatus::Ready,
            'disk' => 'local',
            'path' => 'assets/test/renditions/'.Str::uuid().'.mp4',
            'mime_type' => 'video/mp4',
            'size' => 4096,
            'width' => 1080,
            'height' => 1920,
            'duration_ms' => 12_500,
            'processed_at' => now(),
        ];
    }

    public function kind(RenditionKind $kind): static
    {
        return $this->state(fn (): array => [
            'kind' => $kind,
            'mime_type' => $kind->mimeType(),
            'width' => $kind->frame()[0] ?? 640,
            'height' => $kind->frame()[1] ?? 360,
        ]);
    }

    public function failed(string $error = 'Invalid data found when processing input'): static
    {
        return $this->state(fn (): array => [
            'status' => RenditionStatus::Failed,
            'disk' => null,
            'path' => null,
            'size' => null,
            'width' => null,
            'height' => null,
            'duration_ms' => null,
            'error' => $error,
            'processed_at' => now(),
        ]);
    }

    public function pending(): static
    {
        return $this->state(fn (): array => [
            'status' => RenditionStatus::Pending,
            'disk' => null,
            'path' => null,
            'size' => null,
            'width' => null,
            'height' => null,
            'duration_ms' => null,
            'processed_at' => null,
        ]);
    }
}

<?php

namespace Database\Factories;

use App\Enums\AssetScanStatus;
use App\Models\Asset;
use App\Models\AssetVersion;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<AssetVersion>
 */
class AssetVersionFactory extends Factory
{
    /**
     * A clean PNG as the first version.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'asset_id' => Asset::factory(),
            'number' => 1,
            'disk' => 'local',
            'path' => 'assets/test/'.Str::uuid().'.png',
            'original_name' => 'banner.png',
            'mime_type' => 'image/png',
            'size' => 2048,
            'sha256' => hash('sha256', Str::random(32)),
            'width' => 1080,
            'height' => 1080,
            'scan_status' => AssetScanStatus::Clean,
            'scanned_at' => now(),
        ];
    }
}

<?php

namespace Database\Factories;

use App\Enums\AssetRights;
use App\Enums\AssetScanStatus;
use App\Enums\AssetType;
use App\Models\Asset;
use App\Models\AssetVersion;
use App\Services\Platform\WorkspaceManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Asset>
 */
class AssetFactory extends Factory
{
    /**
     * An image of the default workspace, created by the agency, without a
     * file yet.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'workspace_id' => fn (): int => app(WorkspaceManager::class)->defaultFor((int) TenantContext::id())->getKey(),
            'title' => 'Festive banner '.fake()->unique()->numberBetween(1, 99999),
            'type' => AssetType::Image,
            'tags' => ['festive'],
            'rights' => AssetRights::Owned,
        ];
    }

    /**
     * With a first file version in the given scan state; a usable version
     * becomes the current one.
     */
    public function withVersion(AssetScanStatus $status = AssetScanStatus::Clean): static
    {
        return $this->afterCreating(function (Asset $asset) use ($status): void {
            $version = AssetVersion::factory()->create(['asset_id' => $asset->getKey(), 'scan_status' => $status]);

            if ($status->isUsable()) {
                $asset->forceFill(['current_version_id' => $version->getKey()])->save();
            }
        });
    }
}

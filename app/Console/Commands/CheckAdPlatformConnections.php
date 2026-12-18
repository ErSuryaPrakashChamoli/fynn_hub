<?php

namespace App\Console\Commands;

use App\Models\AdPlatformConnection;
use App\Models\Organization;
use App\Services\Ads\AdPlatformConnections;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('fynnhub:ad-platform-check')]
#[Description('Ask LinkedIn and Microsoft whether they still accept each connected user, and warn before access that cannot be renewed runs out')]
class CheckAdPlatformConnections extends Command
{
    public function handle(AdPlatformConnections $connections): int
    {
        TenantContext::each(function (Organization $organization) use ($connections): void {
            AdPlatformConnection::query()->where('is_active', true)->orderBy('id')->each(function (AdPlatformConnection $connection) use ($connections, $organization): void {
                if (! $connections->oauth($connection->platform)->isConfigured()) {
                    $this->components->warn("{$organization->name}: {$connection->label()} not checked; FLI's {$connection->platform->getLabel()} app is not configured.");

                    return;
                }

                $problem = $connections->check($connection);
                $this->components->info("{$organization->name}: {$connection->label()} ".($problem ?? 'accepted'));
            });
        });

        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Enums\Feature;
use App\Models\Organization;
use App\Services\Platform\Entitlements;
use App\Services\Reputation\ListeningSync;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('fynnhub:listening-sync')]
#[Description('Fetch new mentions of the terms each client tracks from the listening provider')]
class SyncListeningMentions extends Command
{
    public function handle(ListeningSync $sync, Entitlements $entitlements): int
    {
        if (! $sync->isAvailable()) {
            $this->components->info('No listening provider is configured; mentions come in from imported exports.');

            return self::SUCCESS;
        }

        TenantContext::each(function (Organization $organization) use ($sync, $entitlements): void {
            if (! $entitlements->allows(Feature::Reputation, $organization)) {
                return;
            }

            $result = $sync->run();

            if ($result['clients'] > 0) {
                $this->components->info("{$organization->name}: {$result['recorded']} new mentions for {$result['clients']} clients".($result['failed'] === [] ? '.' : ', '.count($result['failed']).' failed.'));
            }
        });

        return self::SUCCESS;
    }
}

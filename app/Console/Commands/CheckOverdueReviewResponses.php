<?php

namespace App\Console\Commands;

use App\Enums\Feature;
use App\Models\Organization;
use App\Services\Platform\Entitlements;
use App\Services\Reputation\ReputationMonitor;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('fynnhub:reputation-overdue')]
#[Description('Alert about review and mention responses past their due time')]
class CheckOverdueReviewResponses extends Command
{
    public function handle(ReputationMonitor $monitor, Entitlements $entitlements): int
    {
        TenantContext::each(function (Organization $organization) use ($monitor, $entitlements): void {
            if (! $entitlements->allows(Feature::Reputation, $organization)) {
                return;
            }

            $overdue = $monitor->run();

            if ($overdue > 0) {
                $this->components->info("{$organization->name}: {$overdue} overdue.");
            }
        });

        return self::SUCCESS;
    }
}

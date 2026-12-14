<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Services\Distribution\DistributionEngine;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('fynnhub:distribution-expire-pools')]
#[Description('Send pool leads nobody claimed in time to the fallback strategy')]
class ExpireDistributionPools extends Command
{
    /**
     * Expires pool entries of every active organization.
     */
    public function handle(DistributionEngine $engine): int
    {
        TenantContext::each(function (Organization $organization) use ($engine): void {
            $expired = $engine->expirePools();

            if ($expired > 0) {
                $this->components->info("{$organization->name}: {$expired} pool leads sent to the fallback.");
            }
        });

        return self::SUCCESS;
    }
}

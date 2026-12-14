<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Services\Clients\ClientRenewalMonitor;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('fynnhub:client-renewals')]
#[Description('Alert about client contracts and agreements nearing expiry, and mark expired ones')]
class CheckClientRenewals extends Command
{
    /**
     * Checks the documents of every active organization.
     */
    public function handle(ClientRenewalMonitor $monitor): int
    {
        TenantContext::each(function (Organization $organization) use ($monitor): void {
            $result = $monitor->run();

            if ($result['alerted'] + $result['expired'] > 0) {
                $this->components->info("{$organization->name}: {$result['alerted']} renewal alert(s), {$result['expired']} document(s) expired.");
            }
        });

        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Services\Lms\LmsReconciler;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('fynnhub:lms-reconcile')]
#[Description('Compare FynnHub with the LMS and recover missed LMS events')]
class ReconcileLms extends Command
{
    /**
     * Reconciles every LMS active organizations and their clients have
     * connected.
     */
    public function handle(LmsReconciler $reconciler): int
    {
        $failed = false;

        TenantContext::each(function (Organization $organization) use ($reconciler, &$failed): void {
            foreach ($reconciler->connections() as $connection) {
                $run = $reconciler->run(connection: $connection);
                $failed = $failed || $run->status === 'failed';
                $client = $connection->workspace === null ? '' : " ({$connection->workspace->name})";

                $this->components->info("{$organization->name}{$client}: reconciliation {$run->status}: {$run->checked} checked, {$run->mismatches} behind, {$run->updated} updated.".($run->error === null ? '' : ' '.$run->error));
            }
        });

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}

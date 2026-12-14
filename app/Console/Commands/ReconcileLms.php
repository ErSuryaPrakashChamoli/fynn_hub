<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Services\Lms\LmsClient;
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
     * Reconciles every active organization that has an LMS connected.
     */
    public function handle(LmsReconciler $reconciler, LmsClient $lms): int
    {
        $failed = false;

        TenantContext::each(function (Organization $organization) use ($reconciler, $lms, &$failed): void {
            if (! $lms->isConfigured()) {
                return;
            }

            $run = $reconciler->run();
            $failed = $failed || $run->status === 'failed';

            $this->components->info("{$organization->name}: reconciliation {$run->status}: {$run->checked} checked, {$run->mismatches} behind, {$run->updated} updated.".($run->error === null ? '' : ' '.$run->error));
        });

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}

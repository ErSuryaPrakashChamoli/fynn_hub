<?php

namespace App\Console\Commands;

use App\Services\Lms\LmsReconciler;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('fynnhub:lms-reconcile')]
#[Description('Compare FynnHub with the LMS and recover missed LMS events')]
class ReconcileLms extends Command
{
    public function handle(LmsReconciler $reconciler): int
    {
        $run = $reconciler->run();

        $this->components->info("Reconciliation {$run->status}: {$run->checked} checked, {$run->mismatches} behind, {$run->updated} updated.".($run->error === null ? '' : ' '.$run->error));

        return $run->status === 'failed' ? self::FAILURE : self::SUCCESS;
    }
}

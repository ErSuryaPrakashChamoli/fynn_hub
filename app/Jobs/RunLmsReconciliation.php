<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\Lms\LmsReconciler;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * A reconciliation started from the admin panel. It runs on the long-running
 * `sync` queue; the hourly scheduled run uses the console command instead.
 */
class RunLmsReconciliation implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public int $uniqueFor = 900;

    public function __construct(public ?int $triggeredById = null)
    {
        $this->onQueue('sync');
    }

    public function handle(LmsReconciler $reconciler): void
    {
        $reconciler->run($this->triggeredById === null ? null : User::query()->find($this->triggeredById));
    }

    /**
     * @return list<string>
     */
    public function tags(): array
    {
        return ['lms', 'reconciliation'];
    }
}

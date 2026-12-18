<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\Lms\LmsReconciler;
use App\Support\Tenancy\TenantContext;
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

    public ?int $organizationId;

    /**
     * Reconciles the organization it is dispatched in (or the one given).
     */
    public function __construct(public ?int $triggeredById = null, ?int $organizationId = null)
    {
        $this->organizationId = $organizationId ?? TenantContext::id();
        $this->onQueue('sync');
    }

    public function uniqueId(): string
    {
        return 'organization:'.($this->organizationId ?? 'none');
    }

    public function handle(LmsReconciler $reconciler): void
    {
        if ($this->organizationId === null) {
            return;
        }

        TenantContext::run($this->organizationId, fn () => $reconciler->runAll($this->triggeredById === null ? null : User::query()->find($this->triggeredById)));
    }

    /**
     * @return list<string>
     */
    public function tags(): array
    {
        return ['lms', 'reconciliation', 'organization:'.$this->organizationId];
    }
}

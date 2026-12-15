<?php

namespace App\Jobs;

use App\Models\WorkflowRun;
use App\Services\Marketing\Workflows\WorkflowEngine;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Takes a workflow run's due steps. Queued when a run starts and, by the
 * scheduler, whenever a run's wait is over.
 */
class AdvanceWorkflowRun implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public int $uniqueFor = 300;

    public ?int $organizationId;

    public function __construct(public int $runId)
    {
        $this->organizationId = TenantContext::id();
        $this->onQueue('marketing');
    }

    public function uniqueId(): string
    {
        return 'workflow-run:'.$this->runId;
    }

    public function handle(WorkflowEngine $engine): void
    {
        TenantContext::run($this->organizationId, function () use ($engine): void {
            $run = WorkflowRun::query()->find($this->runId);

            if ($run !== null) {
                $engine->advance($run);
            }
        });
    }

    /**
     * @return list<string>
     */
    public function tags(): array
    {
        return ['marketing', 'workflow-run:'.$this->runId, 'organization:'.$this->organizationId];
    }
}

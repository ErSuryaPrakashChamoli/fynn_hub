<?php

namespace App\Jobs;

use App\Enums\WorkflowTrigger;
use App\Models\Lead;
use App\Services\Marketing\Workflows\WorkflowEngine;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Starts the workflows that listen for a lead event.
 */
class EnrollLeadInWorkflows implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public ?int $organizationId;

    public function __construct(
        public int $leadId,
        public WorkflowTrigger $trigger,
        public ?string $value = null,
    ) {
        $this->organizationId = TenantContext::id();
        $this->onQueue('marketing');
    }

    public function handle(WorkflowEngine $engine): void
    {
        TenantContext::run($this->organizationId, function () use ($engine): void {
            $lead = Lead::query()->find($this->leadId);

            if ($lead !== null) {
                $engine->enroll($lead, $this->trigger, $this->value);
            }
        });
    }

    /**
     * @return list<string>
     */
    public function tags(): array
    {
        return ['marketing', 'workflow-enrol', 'lead:'.$this->leadId, 'organization:'.$this->organizationId];
    }
}

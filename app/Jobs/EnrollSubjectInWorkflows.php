<?php

namespace App\Jobs;

use App\Enums\WorkflowTrigger;
use App\Services\Marketing\Workflows\WorkflowEngine;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Starts the workflows that listen for an event of the agency's work:
 * content approved or a review received.
 */
class EnrollSubjectInWorkflows implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public ?int $organizationId;

    public function __construct(
        public WorkflowTrigger $trigger,
        public int $subjectId,
        public ?string $value = null,
    ) {
        $this->organizationId = TenantContext::id();
        $this->onQueue('marketing');
    }

    public function handle(WorkflowEngine $engine): void
    {
        TenantContext::run($this->organizationId, function () use ($engine): void {
            $subject = $this->trigger->subjectClass()::query()->find($this->subjectId);

            if ($subject !== null) {
                $engine->enroll($subject, $this->trigger, $this->value);
            }
        });
    }

    /**
     * @return list<string>
     */
    public function tags(): array
    {
        return ['marketing', 'workflow-enrol', $this->trigger->value.':'.$this->subjectId, 'organization:'.$this->organizationId];
    }
}

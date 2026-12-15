<?php

namespace App\Listeners;

use App\Enums\DistributionStatus;
use App\Enums\Feature;
use App\Enums\LmsMilestone;
use App\Enums\LmsOutcome;
use App\Enums\StatusHistoryKind;
use App\Enums\WorkflowTrigger;
use App\Events\LeadStatusChanged;
use App\Jobs\EnrollLeadInWorkflows;
use App\Models\LeadStatusChange;
use App\Services\Marketing\Workflows\WorkflowEngine;
use App\Services\Platform\Entitlements;
use App\Support\Tenancy\TenantContext;

/**
 * Starts workflows on lead events: a new lead, a step reached (from the
 * LMS or recorded by hand), an outcome. Enrolment is queued after the
 * change is committed, so it sees the lead as saved and never slows intake.
 */
class StartLeadWorkflows
{
    public function __construct(
        private WorkflowEngine $engine,
        private Entitlements $entitlements,
    ) {}

    public function handle(LeadStatusChanged $event): void
    {
        $trigger = self::trigger($event->change);

        if ($trigger === null) {
            return;
        }

        $lead = $event->lead;

        TenantContext::run($lead->organization_id, function () use ($lead, $trigger): void {
            if ($this->entitlements->allows(Feature::MarketingAutomation) && $this->engine->listens($lead, $trigger[0])) {
                EnrollLeadInWorkflows::dispatch($lead->getKey(), $trigger[0], $trigger[1])->afterCommit();
            }
        });
    }

    /**
     * @return array{0: WorkflowTrigger, 1: ?string}|null
     */
    public static function trigger(LeadStatusChange $change): ?array
    {
        $to = (string) $change->to_value;

        return match (true) {
            $change->kind === StatusHistoryKind::Intake && $to === 'received' => [WorkflowTrigger::LeadReceived, null],
            $change->kind === StatusHistoryKind::Distribution && $to === DistributionStatus::Delivered->value => [WorkflowTrigger::MilestoneReached, LmsMilestone::LmsAccepted->value],
            $change->kind === StatusHistoryKind::Lms && LmsMilestone::tryFrom($to) !== null => [WorkflowTrigger::MilestoneReached, $to],
            $change->kind === StatusHistoryKind::Lms && LmsOutcome::tryFrom($to) !== null => [WorkflowTrigger::OutcomeRecorded, $to],
            default => null,
        };
    }
}

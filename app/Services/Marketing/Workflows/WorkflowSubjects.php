<?php

namespace App\Services\Marketing\Workflows;

use App\Enums\ContentStage;
use App\Enums\Feature;
use App\Enums\InvoiceStatus;
use App\Enums\ReputationStatus;
use App\Enums\WorkflowStatus;
use App\Enums\WorkflowTrigger;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Resources\ContentItems\ContentItemResource;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Resources\ReputationItems\ReputationItemResource;
use App\Jobs\EnrollSubjectInWorkflows;
use App\Models\ClientRequest;
use App\Models\ContentItem;
use App\Models\Invoice;
use App\Models\ReputationItem;
use App\Models\Workflow;
use App\Models\WorkflowRun;
use App\Services\Platform\Entitlements;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Workflows started by the agency's work rather than a lead: content
 * approved and a review received start them as they happen; a request or
 * an invoice past its due date is found by the scheduler. A run for such
 * work ends as soon as its reason has passed (the invoice is paid, the
 * review answered).
 */
class WorkflowSubjects
{
    /**
     * Overdue items started per workflow and minute; the rest the minute after.
     */
    public const int OverdueBatch = 500;

    public function __construct(
        private WorkflowEngine $engine,
        private Entitlements $entitlements,
    ) {}

    /**
     * Queue enrolment when an active workflow of the client listens for the
     * event, after the change is committed.
     */
    public function fire(Model $subject, WorkflowTrigger $trigger, ?string $value = null): void
    {
        TenantContext::run((int) $subject->getAttribute('organization_id'), function () use ($subject, $trigger, $value): void {
            if ($this->allows($trigger) && $this->engine->listensIn((int) $subject->getAttribute('workspace_id'), $trigger)) {
                EnrollSubjectInWorkflows::dispatch($trigger, (int) $subject->getKey(), $value)->afterCommit();
            }
        });
    }

    /**
     * Start the active workflows of the current organization for the
     * requests and invoices that passed their due date since the workflow
     * was switched on (those already overdue then are left out).
     *
     * @return int the runs started
     */
    public function startOverdue(): int
    {
        $started = 0;

        Workflow::query()
            ->where('status', WorkflowStatus::Active)
            ->whereIn('trigger', [WorkflowTrigger::RequestOverdue, WorkflowTrigger::InvoiceOverdue])
            ->orderBy('id')
            ->get()
            ->each(function (Workflow $workflow) use (&$started): void {
                if (! $this->allows($workflow->trigger)) {
                    return;
                }

                $this->overdueSince($workflow)
                    ->whereNotExists(fn ($query) => $query->selectRaw('1')
                        ->from((new WorkflowRun)->getTable())
                        ->where('workflow_id', $workflow->getKey())
                        ->where('subject_type', $workflow->trigger->subjectClass())
                        ->whereColumn('subject_id', $workflow->trigger === WorkflowTrigger::RequestOverdue ? 'client_requests.id' : 'invoices.id'))
                    ->orderBy('id')
                    ->limit(self::OverdueBatch)
                    ->get()
                    ->each(function (Model $subject) use ($workflow, &$started): void {
                        $started += count($this->engine->enroll($subject, $workflow->trigger));
                    });
            });

        return $started;
    }

    /**
     * Why a run for this work should end before its next step, or null
     * while its reason still holds.
     */
    public static function ended(WorkflowTrigger $trigger, Model $subject): ?string
    {
        return match (true) {
            $subject instanceof ContentItem => match ($subject->stage) {
                ContentStage::Approved => null,
                ContentStage::Archived => 'The content was archived.',
                default => 'The content is no longer approved.',
            },
            $subject instanceof ClientRequest => match (true) {
                ! $subject->status->isOpen() => 'The request was '.mb_lcfirst($subject->status->getLabel()).'.',
                $trigger === WorkflowTrigger::RequestOverdue && ! $subject->isOverdue() => 'The request has a later due date.',
                default => null,
            },
            $subject instanceof ReputationItem => match ($subject->status) {
                ReputationStatus::Responded => 'The review was answered.',
                ReputationStatus::NotNeeded => 'The review needs no reply.',
                default => null,
            },
            $subject instanceof Invoice => match (true) {
                $subject->status === InvoiceStatus::Paid => 'The invoice was paid.',
                $subject->status === InvoiceStatus::Void => 'The invoice was voided.',
                ! $subject->isOverdue() => 'The invoice is no longer overdue.',
                default => null,
            },
            default => null,
        };
    }

    /**
     * The work in a few words, for notifications and the runs list.
     */
    public static function label(Model $subject): string
    {
        return match (true) {
            $subject instanceof ContentItem => '"'.$subject->title.'"',
            $subject instanceof ClientRequest => $subject->reference().': '.$subject->subject,
            $subject instanceof ReputationItem => 'Review by '.($subject->author_name ?? 'someone').($subject->rating === null ? '' : " ({$subject->rating} of 5)"),
            $subject instanceof Invoice => 'Invoice '.$subject->name.($subject->due_date === null ? '' : ', due '.$subject->due_date->format('d M Y')),
            default => class_basename($subject).' #'.$subject->getKey(),
        };
    }

    /**
     * The work's page in the panel.
     */
    public static function url(Model $subject): ?string
    {
        $resource = match (true) {
            $subject instanceof ContentItem => ContentItemResource::class,
            $subject instanceof ClientRequest => ClientRequestResource::class,
            $subject instanceof ReputationItem => ReputationItemResource::class,
            $subject instanceof Invoice => InvoiceResource::class,
            default => null,
        };

        return $resource === null ? null : $resource::getUrl('view', ['record' => $subject], panel: 'admin', tenant: TenantContext::organization());
    }

    /**
     * Whether the plan allows workflows, and the work the trigger is about.
     */
    public function allows(WorkflowTrigger $trigger): bool
    {
        return $this->entitlements->allows(Feature::MarketingAutomation)
            && ($trigger->feature() === null || $this->entitlements->allows($trigger->feature()));
    }

    /**
     * @return Builder<ClientRequest>|Builder<Invoice>
     */
    private function overdueSince(Workflow $workflow): Builder
    {
        $since = ($workflow->activated_at ?? now())->toImmutable();

        return $workflow->trigger === WorkflowTrigger::RequestOverdue
            ? ClientRequest::query()
                ->open()
                ->where('workspace_id', $workflow->workspace_id)
                ->whereNotNull('due_at')
                ->where('due_at', '<', now()->utc())
                ->where('due_at', '>=', $since->utc())
            : Invoice::query()
                ->overdue()
                ->where('workspace_id', $workflow->workspace_id)
                ->whereDate('due_date', '>=', $since->setTimezone(TenantContext::timezone())->subDay()->toDateString());
    }
}

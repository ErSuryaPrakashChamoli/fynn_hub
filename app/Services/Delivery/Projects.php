<?php

namespace App\Services\Delivery;

use App\Enums\Feature;
use App\Enums\Permission;
use App\Enums\ProjectStatus;
use App\Enums\TaskStatus;
use App\Enums\UserRole;
use App\Models\Invoice;
use App\Models\Membership;
use App\Models\Project;
use App\Models\ProjectMilestone;
use App\Models\ProjectTask;
use App\Models\User;
use App\Notifications\ProjectNotification;
use App\Services\Audit\AuditLogger;
use App\Services\Finance\Invoicing;
use App\Services\Platform\Entitlements;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * A project's life: status changes, tasks assigned and worked, milestones
 * completed and invoiced. Every change is row-locked and audited; a
 * milestone is invoiced at most once, while its invoice counts.
 */
class Projects
{
    public function __construct(
        private Entitlements $entitlements,
        private Invoicing $invoicing,
        private AuditLogger $audit,
    ) {}

    /**
     * Completing needs every task finished or cancelled and every milestone
     * completed.
     */
    public function changeStatus(Project $project, ProjectStatus $to, User $actor): void
    {
        DB::transaction(function () use ($project, $to, $actor): void {
            $locked = Project::query()->lockForUpdate()->findOrFail($project->getKey());
            $from = $locked->status;

            if (! $from->canMoveTo($to)) {
                throw ValidationException::withMessages(['status' => "A project that is {$from->getLabel()} cannot become {$to->getLabel()}."]);
            }

            if ($to === ProjectStatus::Completed) {
                $openTasks = $locked->tasks()->open()->count();
                $openMilestones = $locked->milestones()->whereNull('completed_at')->count();

                if ($openTasks > 0) {
                    throw ValidationException::withMessages(['status' => "{$openTasks} ".str('task')->plural($openTasks).' still open. Finish or cancel them first.']);
                }

                if ($openMilestones > 0) {
                    throw ValidationException::withMessages(['status' => "{$openMilestones} ".str('milestone')->plural($openMilestones).' not completed yet.']);
                }
            }

            $locked->forceFill(['status' => $to, 'completed_at' => $to === ProjectStatus::Completed ? now() : null])->save();
            $project->setRawAttributes($locked->getAttributes(), true);

            $this->audit->log('project.status_changed', "\"{$locked->name}\" is now {$to->getLabel()}", $locked, ['from' => $from->value, 'to' => $to->value], $actor);
        });
    }

    /**
     * Give a task to a member of the delivery team who can see the client, or
     * to nobody.
     */
    public function assignTask(ProjectTask $task, ?User $assignee, User $actor): void
    {
        if ($assignee !== null && ! $this->canWorkOn($assignee, $task->workspace_id)) {
            throw ValidationException::withMessages(['assignee_user_id' => 'Assign the task to a member of the delivery team who works for this client.']);
        }

        $task->forceFill(['assignee_user_id' => $assignee?->getKey()])->save();
        $this->audit->log('project.task_assigned', "\"{$task->title}\" assigned to ".($assignee?->name ?? 'nobody'), $task, ['assignee_user_id' => $assignee?->getKey()], $actor);

        if ($assignee !== null && ! $assignee->is($actor)) {
            $this->notify(collect([$assignee]), $task->project, 'Task assigned to you', $task->title, $actor);
        }
    }

    /**
     * Move a task. Work on a planned project starts the project; a task of a
     * completed milestone cannot be reopened.
     */
    public function moveTask(ProjectTask $task, TaskStatus $to, User $actor): void
    {
        DB::transaction(function () use ($task, $to, $actor): void {
            $locked = ProjectTask::query()->with(['project', 'milestone'])->lockForUpdate()->findOrFail($task->getKey());
            $from = $locked->status;
            $project = $locked->project;

            if ($from === $to) {
                return;
            }

            if (! $project->status->isOpen()) {
                throw ValidationException::withMessages(['status' => "The project is {$project->status->getLabel()}. Reopen it to change its tasks."]);
            }

            if ($to->isOpen() && $locked->milestone?->isCompleted()) {
                throw ValidationException::withMessages(['status' => 'Its milestone is completed. Reopen the milestone first.']);
            }

            if ($project->status === ProjectStatus::Planned && in_array($to, [TaskStatus::InProgress, TaskStatus::Done], true)) {
                $this->changeStatus($project, ProjectStatus::Active, $actor);
            }

            $locked->forceFill(['status' => $to, 'completed_at' => $to === TaskStatus::Done ? now() : null])->save();
            $task->setRawAttributes($locked->getAttributes(), true);

            $this->audit->log('project.task_status_changed', "\"{$locked->title}\" is now {$to->getLabel()}", $locked, ['from' => $from->value, 'to' => $to->value], $actor);
        });
    }

    /**
     * Complete a milestone whose tasks are all finished or cancelled; the
     * manager and the client's users are told.
     */
    public function completeMilestone(ProjectMilestone $milestone, User $actor): void
    {
        DB::transaction(function () use ($milestone, $actor): void {
            $locked = ProjectMilestone::query()->with('project')->lockForUpdate()->findOrFail($milestone->getKey());

            if ($locked->isCompleted()) {
                throw ValidationException::withMessages(['milestone' => 'This milestone is already completed.']);
            }

            $openTasks = $locked->tasks()->open()->count();

            if ($openTasks > 0) {
                throw ValidationException::withMessages(['milestone' => "{$openTasks} ".str('task')->plural($openTasks).' of this milestone still open.']);
            }

            $locked->forceFill(['completed_at' => now(), 'completed_by_user_id' => $actor->getKey()])->save();
            $milestone->setRawAttributes($locked->getAttributes(), true);

            $this->audit->log('project.milestone_completed', "Milestone \"{$locked->name}\" of \"{$locked->project->name}\" completed", $locked, [], $actor);
            $this->notify($this->clientUsers($locked->project)->push($locked->project->manager), $locked->project, 'Milestone reached', $locked->name, $actor);
        });
    }

    /**
     * Reopen a completed milestone that is not on an invoice that counts.
     */
    public function reopenMilestone(ProjectMilestone $milestone, User $actor): void
    {
        DB::transaction(function () use ($milestone, $actor): void {
            $locked = ProjectMilestone::query()->with('invoice')->lockForUpdate()->findOrFail($milestone->getKey());

            if ($locked->isInvoiced()) {
                throw ValidationException::withMessages(['milestone' => 'This milestone is invoiced. Delete the draft invoice or void the issued one first.']);
            }

            $locked->forceFill(['completed_at' => null, 'completed_by_user_id' => null])->save();
            $milestone->setRawAttributes($locked->getAttributes(), true);

            $this->audit->log('project.milestone_reopened', "Milestone \"{$locked->name}\" reopened", $locked, [], $actor);
        });
    }

    /**
     * A draft invoice for a completed milestone with an amount, once: a
     * second request, even at the same moment, is refused while the first
     * invoice counts (deleting the draft or voiding the invoice frees it).
     */
    public function invoiceMilestone(ProjectMilestone $milestone, User $actor): Invoice
    {
        if (! $this->entitlements->allows(Feature::Finance)) {
            throw ValidationException::withMessages(['milestone' => 'Invoicing is not included in your plan.']);
        }

        if (! $actor->hasPermission(Permission::ManageFinance)) {
            throw ValidationException::withMessages(['milestone' => 'Only members who manage finance can invoice.']);
        }

        return DB::transaction(function () use ($milestone, $actor): Invoice {
            $locked = ProjectMilestone::query()->with(['invoice', 'project.workspace'])->lockForUpdate()->findOrFail($milestone->getKey());

            if (! $locked->isCompleted()) {
                throw ValidationException::withMessages(['milestone' => 'Complete the milestone before invoicing it.']);
            }

            if ($locked->amount === null || (float) $locked->amount <= 0) {
                throw ValidationException::withMessages(['milestone' => 'Give the milestone an amount before invoicing it.']);
            }

            if ($locked->isInvoiced()) {
                throw ValidationException::withMessages(['milestone' => 'This milestone is already invoiced ('.($locked->invoice->number ?? 'draft').').']);
            }

            $project = $locked->project;
            $invoice = $this->invoicing->draft(
                $project->workspace,
                [['description' => "{$project->name} — {$locked->name}", 'unit_price' => $locked->amount]],
                $actor,
                $project->currency,
            );

            $locked->forceFill(['invoice_id' => $invoice->getKey()])->save();
            $milestone->setRawAttributes($locked->getAttributes(), true);

            $this->audit->log('project.milestone_invoiced', "Milestone \"{$locked->name}\" of \"{$project->name}\" invoiced", $locked, ['invoice_id' => $invoice->getKey(), 'amount' => (string) $locked->amount], $actor);

            return $invoice;
        });
    }

    /**
     * An active member who works on delivery (not a client user) and sees the
     * client's workspace.
     */
    public function canWorkOn(User $user, ?int $workspaceId): bool
    {
        $membership = $user->currentMembership();

        if ($user->is_active === false || $membership === null || ! $membership->grants(Permission::ViewDelivery) || $membership->grants(Permission::UseClientPortal)) {
            return false;
        }

        $visible = $membership->visibleWorkspaceIds();

        return $visible === null || in_array($workspaceId, $visible, true);
    }

    /**
     * @return Collection<int, User|null>
     */
    private function clientUsers(Project $project): Collection
    {
        return Membership::query()
            ->where('organization_id', $project->organization_id)
            ->where('role', UserRole::Client)
            ->where('is_active', true)
            ->whereHas('workspaces', fn ($query) => $query->whereKey($project->workspace_id))
            ->with('user')
            ->get()
            ->map(fn (Membership $membership): ?User => $membership->user);
    }

    /**
     * @param  Collection<int, User|null>  $recipients
     */
    private function notify(Collection $recipients, Project $project, string $headline, ?string $detail, User $actor): void
    {
        $recipients = $recipients
            ->filter(fn (?User $user): bool => $user !== null && $user->is_active !== false && ! $user->is($actor))
            ->unique('id')
            ->values();

        if ($recipients->isEmpty()) {
            return;
        }

        $url = route('filament.admin.resources.projects.view', ['tenant' => $project->organization?->slug, 'record' => $project->getKey()]);

        Notification::send($recipients, new ProjectNotification($project, $headline, $detail, $url));
    }
}

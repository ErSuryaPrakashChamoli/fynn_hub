<?php

use App\Enums\InvoiceStatus;
use App\Enums\Plan;
use App\Enums\ProjectStatus;
use App\Enums\TaskStatus;
use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\Project;
use App\Models\ProjectMilestone;
use App\Models\ProjectTask;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\ProjectNotification;
use App\Services\Delivery\Projects;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    $this->projects = app(Projects::class);
    $this->manager = User::factory()->role(UserRole::AccountManager)->create();
    $this->finance = User::factory()->role(UserRole::Owner)->create();
    $this->client = Workspace::factory()->create(['name' => 'Sunrise Foods']);
    $this->project = Project::factory()->status(ProjectStatus::Planned)->create(['workspace_id' => $this->client->id, 'name' => 'Website rebuild', 'manager_user_id' => $this->manager->id]);
});

it('starts a planned project when work on one of its tasks begins', function () {
    $task = ProjectTask::factory()->create(['project_id' => $this->project->id]);

    $this->projects->moveTask($task, TaskStatus::InProgress, $this->manager);

    expect($this->project->refresh()->status)->toBe(ProjectStatus::Active)
        ->and($task->refresh()->status)->toBe(TaskStatus::InProgress)
        ->and(AuditLog::query()->where('action', 'project.task_status_changed')->exists())->toBeTrue();
});

it('measures progress over the tasks that are not cancelled', function () {
    ProjectTask::factory()->status(TaskStatus::Done)->count(2)->create(['project_id' => $this->project->id]);
    ProjectTask::factory()->status(TaskStatus::ToDo)->create(['project_id' => $this->project->id]);
    ProjectTask::factory()->status(TaskStatus::Cancelled)->create(['project_id' => $this->project->id]);

    expect($this->project->progress())->toBe(66)
        ->and(Project::factory()->create()->progress())->toBeNull();
});

it('completes a project only when its tasks and milestones are finished', function () {
    $this->project->update(['status' => ProjectStatus::Active]);
    $task = ProjectTask::factory()->create(['project_id' => $this->project->id]);
    $milestone = ProjectMilestone::factory()->create(['project_id' => $this->project->id]);

    expect(fn () => $this->projects->changeStatus($this->project, ProjectStatus::Completed, $this->manager))
        ->toThrow(ValidationException::class, '1 task still open');

    $this->projects->moveTask($task, TaskStatus::Done, $this->manager);

    expect(fn () => $this->projects->changeStatus($this->project, ProjectStatus::Completed, $this->manager))
        ->toThrow(ValidationException::class, '1 milestone not completed yet');

    $this->projects->completeMilestone($milestone, $this->manager);
    $this->projects->changeStatus($this->project, ProjectStatus::Completed, $this->manager);

    expect($this->project->refresh()->status)->toBe(ProjectStatus::Completed)
        ->and($this->project->completed_at)->not->toBeNull()
        ->and(fn () => $this->projects->moveTask($task, TaskStatus::ToDo, $this->manager))
        ->toThrow(ValidationException::class, 'The project is Completed');
});

it('refuses a status change the project cannot make', function () {
    expect(fn () => $this->projects->changeStatus($this->project, ProjectStatus::OnHold, $this->manager))
        ->toThrow(ValidationException::class, 'A project that is Planned cannot become On hold');
});

it('assigns a task only to the delivery team members who work for the client, and tells them', function () {
    $task = ProjectTask::factory()->create(['project_id' => $this->project->id]);
    $designer = User::factory()->role(UserRole::Operations)->create();
    $otherClientOnly = User::factory()->role(UserRole::Operations, access: WorkspaceAccess::Selected)->create();
    $clientUser = User::factory()->role(UserRole::Client, access: WorkspaceAccess::Selected)->create();
    $clientUser->currentMembership()->workspaces()->sync([$this->client->id]);
    $otherClientOnly->currentMembership()->workspaces()->sync([Workspace::factory()->create()->id]);

    expect(fn () => $this->projects->assignTask($task, $clientUser, $this->manager))->toThrow(ValidationException::class, 'member of the delivery team')
        ->and(fn () => $this->projects->assignTask($task, $otherClientOnly, $this->manager))->toThrow(ValidationException::class, 'member of the delivery team');

    $this->projects->assignTask($task, $designer, $this->manager);

    expect($task->refresh()->assignee_user_id)->toBe($designer->id);
    Notification::assertSentTo($designer, ProjectNotification::class, fn (ProjectNotification $notification): bool => $notification->headline === 'Task assigned to you');
});

it('completes a milestone only when its own tasks are finished, and tells the client and manager', function () {
    $milestone = ProjectMilestone::factory()->create(['project_id' => $this->project->id, 'name' => 'Design approved']);
    $task = ProjectTask::factory()->create(['project_id' => $this->project->id, 'project_milestone_id' => $milestone->id]);
    ProjectTask::factory()->create(['project_id' => $this->project->id]);
    $clientUser = User::factory()->role(UserRole::Client, access: WorkspaceAccess::Selected)->create();
    $clientUser->currentMembership()->workspaces()->sync([$this->client->id]);

    expect(fn () => $this->projects->completeMilestone($milestone, $this->finance))->toThrow(ValidationException::class, '1 task of this milestone still open');

    $this->projects->moveTask($task, TaskStatus::Done, $this->finance);
    $this->projects->completeMilestone($milestone, $this->finance);

    expect($milestone->refresh()->completed_by_user_id)->toBe($this->finance->id);
    Notification::assertSentTo([$clientUser, $this->manager], ProjectNotification::class, fn (ProjectNotification $notification): bool => $notification->headline === 'Milestone reached');
});

it('keeps a task under a milestone of its own project only', function () {
    $otherMilestone = ProjectMilestone::factory()->create();

    expect(fn () => ProjectTask::factory()->create(['project_id' => $this->project->id, 'project_milestone_id' => $otherMilestone->id]))
        ->toThrow(ValidationException::class, 'Choose a milestone of this project');
});

it('invoices a completed milestone once, as a draft for the client', function () {
    $this->project->update(['currency' => 'INR']);
    $milestone = ProjectMilestone::factory()->completed()->create(['project_id' => $this->project->id, 'name' => 'Launch', 'amount' => '75000.00']);

    $invoice = $this->projects->invoiceMilestone($milestone, $this->finance);

    expect($invoice->status)->toBe(InvoiceStatus::Draft)
        ->and($invoice->workspace_id)->toBe($this->client->id)
        ->and($invoice->lines()->sole()->description)->toBe('Website rebuild — Launch')
        ->and((string) $invoice->subtotal)->toBe('75000.00')
        ->and($milestone->refresh()->invoice_id)->toBe($invoice->id)
        ->and(fn () => $this->projects->invoiceMilestone($milestone, $this->finance))
        ->toThrow(ValidationException::class, 'already invoiced');

    expect(Invoice::query()->count())->toBe(1)
        ->and(fn () => $this->projects->reopenMilestone($milestone, $this->finance))
        ->toThrow(ValidationException::class, 'This milestone is invoiced');
});

it('lets a milestone be invoiced again once its invoice is deleted or voided', function () {
    $milestone = ProjectMilestone::factory()->completed()->create(['project_id' => $this->project->id]);

    $this->projects->invoiceMilestone($milestone, $this->finance)->delete();
    $second = $this->projects->invoiceMilestone($milestone->refresh(), $this->finance);
    $second->forceFill(['status' => InvoiceStatus::Void])->save();
    $third = $this->projects->invoiceMilestone($milestone->refresh(), $this->finance);

    expect($milestone->refresh()->invoice_id)->toBe($third->id);
});

it('invoices only a completed milestone with an amount, for finance members on plans with invoicing', function () {
    $open = ProjectMilestone::factory()->create(['project_id' => $this->project->id]);
    $unpriced = ProjectMilestone::factory()->completed()->create(['project_id' => $this->project->id, 'amount' => null]);
    $priced = ProjectMilestone::factory()->completed()->create(['project_id' => $this->project->id]);

    expect(fn () => $this->projects->invoiceMilestone($open, $this->finance))->toThrow(ValidationException::class, 'Complete the milestone')
        ->and(fn () => $this->projects->invoiceMilestone($unpriced, $this->finance))->toThrow(ValidationException::class, 'Give the milestone an amount')
        ->and(fn () => $this->projects->invoiceMilestone($priced, $this->manager))->toThrow(ValidationException::class, 'Only members who manage finance');

    $this->organization->update(['plan' => Plan::Business]);

    expect(fn () => $this->projects->invoiceMilestone($priced, $this->finance))->toThrow(ValidationException::class, 'not included in your plan');
});

it('keeps each organization\'s projects to itself', function () {
    $other = Organization::factory()->create();
    TenantContext::run($other, fn () => Project::factory()->create(['name' => 'Their project']));

    expect(Project::query()->pluck('name')->all())->toBe(['Website rebuild']);
});

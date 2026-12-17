<?php

use App\Enums\ContentStage;
use App\Enums\ContentTaskKind;
use App\Enums\DeliverableStatus;
use App\Enums\ReviewDecision;
use App\Enums\TaskStatus;
use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Models\ContentItem;
use App\Models\ContentTask;
use App\Models\Deliverable;
use App\Models\Membership;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\ContentNotification;
use App\Services\Content\ContentTasks;
use App\Services\Content\ContentWorkflow;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    $this->manager = User::factory()->role(UserRole::AccountManager)->create();
    $this->writer = User::factory()->role(UserRole::Operations)->create();
    $this->editor = User::factory()->role(UserRole::Operations)->create();
    $this->workspace = Workspace::factory()->create(['account_manager_user_id' => $this->manager->id]);
    $this->item = ContentItem::factory()->stage(ContentStage::InProduction)->create([
        'workspace_id' => $this->workspace->id,
        'assigned_to_user_id' => $this->writer->id,
    ]);
    $this->tasks = app(ContentTasks::class);
    $this->workflow = app(ContentWorkflow::class);
});

it('keeps content out of review until every production task is done or cancelled', function () {
    $design = $this->tasks->add($this->item, ContentTaskKind::Design, null, $this->editor, null, null, $this->manager);
    $edit = $this->tasks->add($this->item, ContentTaskKind::VideoEdit, '15-second cut', null, null, null, $this->manager);

    expect(fn () => $this->workflow->submit($this->item, $this->writer, 'Rates from 8.35%', []))
        ->toThrow(ValidationException::class, '2 production tasks are still open (Design, Video edit: 15-second cut). Finish or cancel them before submitting.');
    expect($this->item->fresh())->stage->toBe(ContentStage::InProduction)->current_version->toBe(0);

    $this->tasks->move($design, TaskStatus::Done, $this->editor);
    $this->tasks->move($edit, TaskStatus::Cancelled, $this->manager);
    $this->workflow->submit($this->item, $this->writer, 'Rates from 8.35%', []);

    expect($this->item->fresh()->stage)->toBe(ContentStage::InternalReview)
        ->and($design->fresh()->completed_at)->not->toBeNull();
});

it('assigns a task only to a member of the content team who works for the client', function () {
    $elsewhere = User::factory()->role(UserRole::Operations, $this->organization, WorkspaceAccess::Selected)->create();
    Membership::query()->where('user_id', $elsewhere->id)->sole()->workspaces()->sync([Workspace::factory()->create()->id]);
    $client = User::factory()->role(UserRole::Client, $this->organization, WorkspaceAccess::Selected)->create();
    Membership::query()->where('user_id', $client->id)->sole()->workspaces()->sync([$this->workspace->id]);
    $task = ContentTask::factory()->create(['content_item_id' => $this->item->id]);

    foreach ([$elsewhere, $client] as $outsider) {
        expect(fn () => $this->tasks->assign($task, $outsider, $this->manager))
            ->toThrow(ValidationException::class, 'Assign the task to a member of the content team who works for this client.');
    }

    $this->tasks->assign($task, $this->editor, $this->manager);

    expect($task->fresh()->assignee_user_id)->toBe($this->editor->id);
    Notification::assertSentTo($this->editor, ContentNotification::class, fn (ContentNotification $notification): bool => $notification->headline === "{$task->kind->getLabel()} task assigned to you");
    Notification::assertNotSentTo([$elsewhere, $client], ContentNotification::class);
});

it('puts a brief in production when work on one of its tasks starts', function () {
    $deliverable = Deliverable::factory()->create(['workspace_id' => $this->workspace->id]);
    $brief = ContentItem::factory()->stage(ContentStage::Briefed)->create(['workspace_id' => $this->workspace->id, 'deliverable_id' => $deliverable->id]);
    $task = $this->tasks->add($brief, ContentTaskKind::Script, null, $this->writer, null, null, $this->manager);

    $this->tasks->move($task, TaskStatus::InProgress, $this->writer);

    expect($brief->fresh()->stage)->toBe(ContentStage::InProduction)
        ->and($deliverable->fresh()->status)->toBe(DeliverableStatus::InProgress);
});

it('freezes the tasks while the content is in review and opens them again when changes are asked for', function () {
    $task = ContentTask::factory()->status(TaskStatus::Done)->create(['content_item_id' => $this->item->id]);
    $this->workflow->submit($this->item, $this->writer, 'Draft', []);

    expect(fn () => $this->tasks->move($task, TaskStatus::ToDo, $this->writer))
        ->toThrow(ValidationException::class, 'The content is in Internal review. Its tasks change only before it goes to review or when it comes back for changes.')
        ->and(fn () => $this->tasks->add($this->item, ContentTaskKind::Caption, null, null, null, null, $this->manager))
        ->toThrow(ValidationException::class, 'The content is in Internal review.');

    $this->workflow->reviewInternally($this->item, $this->manager, ReviewDecision::ChangesRequested, 'Recut the video');
    $this->tasks->move($task, TaskStatus::ToDo, $this->manager);

    expect($task->fresh())->status->toBe(TaskStatus::ToDo)->completed_at->toBeNull();
});

it('tells the producer when the last open task closes', function () {
    [$first, $second] = ContentTask::factory()->count(2)->create(['content_item_id' => $this->item->id]);

    $this->tasks->move($first, TaskStatus::Done, $this->editor);
    Notification::assertNotSentTo($this->writer, ContentNotification::class);

    $this->tasks->move($second, TaskStatus::Done, $this->editor);
    Notification::assertSentTo($this->writer, ContentNotification::class, fn (ContentNotification $notification): bool => $notification->headline === 'Production tasks finished');
});

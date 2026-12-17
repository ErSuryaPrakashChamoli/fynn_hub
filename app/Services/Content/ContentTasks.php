<?php

namespace App\Services\Content;

use App\Enums\ContentStage;
use App\Enums\ContentTaskKind;
use App\Enums\Permission;
use App\Enums\TaskStatus;
use App\Models\ContentItem;
use App\Models\ContentTask;
use App\Models\User;
use App\Notifications\ContentNotification;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Splits a content item's production between people: the caption, the
 * script, the design and the video edit, each with its own assignee, due
 * date and status. Tasks change only before the first submission or when
 * the content is back for changes, and the item cannot be submitted for
 * review while one is open (ContentWorkflow::submit). Starting a task on an
 * item that is still an idea or a brief starts its production.
 */
class ContentTasks
{
    public function __construct(private AuditLogger $audit, private ContentWorkflow $workflow) {}

    public function add(ContentItem $item, ContentTaskKind $kind, ?string $title, ?User $assignee, ?string $dueOn, ?string $estimatedHours, User $actor): ContentTask
    {
        $task = DB::transaction(function () use ($item, $kind, $title, $dueOn, $estimatedHours): ContentTask {
            $locked = $this->lockOpenItem($item);

            return $locked->tasks()->create([
                'organization_id' => $locked->organization_id,
                'kind' => $kind,
                'title' => filled($title) ? mb_substr(trim((string) $title), 0, 200) : null,
                'status' => TaskStatus::ToDo,
                'due_on' => filled($dueOn) ? $dueOn : null,
                'estimated_hours' => filled($estimatedHours) ? $estimatedHours : null,
            ]);
        });

        if ($assignee !== null) {
            $this->assign($task, $assignee, $actor);
        }

        return $task;
    }

    /**
     * Give the task to a member of the content team who works for the
     * client, or to nobody.
     */
    public function assign(ContentTask $task, ?User $assignee, User $actor): void
    {
        if ($assignee !== null && ! $this->canWorkOn($assignee, $task->workspace_id)) {
            throw ValidationException::withMessages(['assignee_user_id' => 'Assign the task to a member of the content team who works for this client.']);
        }

        if ((int) $task->assignee_user_id === (int) $assignee?->getKey()) {
            return;
        }

        $task->forceFill(['assignee_user_id' => $assignee?->getKey()])->save();
        $this->audit->log('content.task_assigned', "{$task->label()} assigned to ".($assignee?->name ?? 'nobody'), $task, ['assignee_user_id' => $assignee?->getKey()], $actor);

        if ($assignee !== null && ! $assignee->is($actor)) {
            $due = $task->due_on === null ? null : 'Due '.$task->due_on->format('d M Y');
            $this->notify($assignee, $task->contentItem, "{$task->kind->getLabel()} task assigned to you", $due);
        }
    }

    /**
     * Move a task along. Starting or finishing work on an idea or a brief
     * puts the content in production; when the last open task closes, the
     * person producing the content is told it can go to review.
     */
    public function move(ContentTask $task, TaskStatus $to, User $actor): void
    {
        $startsProduction = false;
        $lastClosed = false;

        DB::transaction(function () use ($task, $to, $actor, &$startsProduction, &$lastClosed): void {
            $item = $this->lockOpenItem($task->contentItem);
            $locked = ContentTask::query()->lockForUpdate()->findOrFail($task->getKey());
            $from = $locked->status;

            if ($from === $to) {
                return;
            }

            $locked->forceFill([
                'status' => $to,
                'completed_at' => $to === TaskStatus::Done ? now() : null,
            ])->save();
            $task->setRawAttributes($locked->getAttributes(), true);

            $this->audit->log('content.task_moved', "{$locked->label()} on \"{$item->title}\" is now {$to->getLabel()}", $locked, ['from' => $from->value, 'to' => $to->value], $actor);

            $startsProduction = in_array($item->stage, [ContentStage::Idea, ContentStage::Briefed], true)
                && in_array($to, [TaskStatus::InProgress, TaskStatus::Done], true);

            if ($startsProduction) {
                $this->workflow->startProduction($item, $actor);
            }

            $lastClosed = $from->isOpen() && ! $to->isOpen() && ! $item->tasks()->open()->exists();
        });

        $item = $task->contentItem()->first();

        if ($lastClosed && $item?->assignee !== null && ! $item->assignee->is($actor)) {
            $this->notify($item->assignee, $item, 'Production tasks finished', 'Every task on this content is done or cancelled: it can go to review.');
        }
    }

    public function delete(ContentTask $task): void
    {
        DB::transaction(function () use ($task): void {
            $this->lockOpenItem($task->contentItem);
            $task->delete();
        });
    }

    public function canWorkOn(User $user, ?int $workspaceId): bool
    {
        $membership = $user->currentMembership();

        if ($user->is_active === false || $membership === null || ! $membership->grants(Permission::ViewContent) || $membership->grants(Permission::UseClientPortal)) {
            return false;
        }

        $visible = $membership->visibleWorkspaceIds();

        return $visible === null || in_array($workspaceId, $visible, true);
    }

    /**
     * Lock the item, so a submission and a task change cannot cross, and
     * refuse when its production is closed.
     */
    private function lockOpenItem(ContentItem $item): ContentItem
    {
        $locked = ContentItem::query()->lockForUpdate()->findOrFail($item->getKey());

        if (! $locked->stage->acceptsProductionWork()) {
            throw ValidationException::withMessages(['status' => "The content is in {$locked->stage->getLabel()}. Its tasks change only before it goes to review or when it comes back for changes."]);
        }

        return $locked;
    }

    private function notify(User $recipient, ContentItem $item, string $headline, ?string $detail): void
    {
        if ($recipient->is_active === false || $recipient->currentMembership() === null) {
            return;
        }

        $url = route('filament.admin.resources.content-items.view', ['tenant' => $item->organization?->slug, 'record' => $item->getKey()]);

        $recipient->notify(new ContentNotification($item, $headline, $detail, $url));
    }
}

<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use App\Concerns\RecordsAuditTrail;
use App\Enums\ContentTaskKind;
use App\Enums\TaskStatus;
use Database\Factories\ContentTaskFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A production task of a content item: the caption, the script, the design
 * or the video edit, done by its own person. Changes go through
 * ContentTasks; an item cannot go to review while one is open.
 */
#[Fillable(['organization_id', 'workspace_id', 'content_item_id', 'kind', 'title', 'status', 'assignee_user_id', 'due_on', 'estimated_hours', 'completed_at'])]
class ContentTask extends Model
{
    /** @use HasFactory<ContentTaskFactory> */
    use BelongsToOrganization, BelongsToWorkspace, HasFactory, RecordsAuditTrail;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => ContentTaskKind::class,
            'status' => TaskStatus::class,
            'due_on' => 'date',
            'estimated_hours' => 'decimal:2',
            'completed_at' => 'datetime',
        ];
    }

    /**
     * A task belongs to its content item's client.
     */
    protected static function booted(): void
    {
        static::saving(function (ContentTask $task): void {
            $task->workspace_id = ContentItem::query()->whereKey($task->content_item_id)->value('workspace_id');
        });
    }

    /**
     * The kind, followed by the title when it adds something.
     */
    public function label(): string
    {
        return filled($this->title) ? "{$this->kind->getLabel()}: {$this->title}" : $this->kind->getLabel();
    }

    public function isOverdue(): bool
    {
        return $this->status->isOpen() && $this->due_on !== null && $this->due_on->endOfDay()->isPast();
    }

    /**
     * @param  Builder<ContentTask>  $query
     */
    public function scopeOpen(Builder $query): void
    {
        $query->whereIn('status', TaskStatus::openStatuses());
    }

    /**
     * @return BelongsTo<ContentItem, $this>
     */
    public function contentItem(): BelongsTo
    {
        return $this->belongsTo(ContentItem::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_user_id');
    }
}

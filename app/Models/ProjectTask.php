<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use App\Concerns\RecordsAuditTrail;
use App\Enums\TaskStatus;
use Database\Factories\ProjectTaskFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

/**
 * A task in a project, optionally under one of its milestones. Assignment
 * and status changes go through Projects.
 */
#[Fillable(['organization_id', 'workspace_id', 'project_id', 'project_milestone_id', 'title', 'description', 'status', 'assignee_user_id', 'due_on', 'estimated_hours', 'position', 'completed_at'])]
class ProjectTask extends Model
{
    /** @use HasFactory<ProjectTaskFactory> */
    use BelongsToOrganization, BelongsToWorkspace, HasFactory, RecordsAuditTrail;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => TaskStatus::class,
            'due_on' => 'date',
            'estimated_hours' => 'decimal:2',
            'position' => 'integer',
            'completed_at' => 'datetime',
        ];
    }

    /**
     * A task belongs to its project's client, and only to a milestone of the
     * same project.
     */
    protected static function booted(): void
    {
        static::saving(function (ProjectTask $task): void {
            $task->workspace_id = Project::query()->whereKey($task->project_id)->value('workspace_id');

            if ($task->project_milestone_id !== null
                && ! ProjectMilestone::query()->whereKey($task->project_milestone_id)->where('project_id', $task->project_id)->exists()) {
                throw ValidationException::withMessages(['project_milestone_id' => 'Choose a milestone of this project.']);
            }
        });
    }

    public function isOverdue(): bool
    {
        return $this->status->isOpen() && $this->due_on !== null && $this->due_on->endOfDay()->isPast();
    }

    /**
     * @param  Builder<ProjectTask>  $query
     */
    public function scopeOpen(Builder $query): void
    {
        $query->whereIn('status', TaskStatus::openStatuses());
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * @return BelongsTo<ProjectMilestone, $this>
     */
    public function milestone(): BelongsTo
    {
        return $this->belongsTo(ProjectMilestone::class, 'project_milestone_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_user_id');
    }
}

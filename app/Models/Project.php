<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use App\Concerns\RecordsAuditTrail;
use App\Enums\ProjectStatus;
use App\Enums\TaskStatus;
use App\Support\Tenancy\TenantContext;
use Database\Factories\ProjectFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

/**
 * One-off work for a client, with milestones (some invoiced) and tasks.
 * Status changes go through Projects.
 */
#[Fillable(['organization_id', 'workspace_id', 'name', 'description', 'status', 'manager_user_id', 'starts_on', 'due_on', 'budget', 'currency', 'completed_at'])]
class Project extends Model
{
    /** @use HasFactory<ProjectFactory> */
    use BelongsToOrganization, BelongsToWorkspace, HasFactory, RecordsAuditTrail;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ProjectStatus::class,
            'starts_on' => 'date',
            'due_on' => 'date',
            'budget' => 'decimal:2',
            'completed_at' => 'datetime',
        ];
    }

    /**
     * A project belongs to a client the current member can see, and is
     * managed by a member of the same organization.
     */
    protected static function booted(): void
    {
        static::saving(function (Project $project): void {
            if ($project->isDirty('workspace_id') && ! Workspace::query()->whereKey($project->workspace_id)->exists()) {
                throw ValidationException::withMessages(['workspace_id' => 'Choose one of your clients.']);
            }

            if ($project->manager_user_id !== null && $project->isDirty('manager_user_id')
                && ! Membership::query()->where('organization_id', $project->organization_id ?? TenantContext::id())->where('user_id', $project->manager_user_id)->where('is_active', true)->exists()) {
                throw ValidationException::withMessages(['manager_user_id' => 'Choose a member of this organization.']);
            }
        });
    }

    public function isOverdue(): bool
    {
        return $this->status->isOpen() && $this->due_on !== null && $this->due_on->endOfDay()->isPast();
    }

    /**
     * The share of its tasks done, cancelled ones left out; null without tasks.
     */
    public function progress(): ?int
    {
        $counts = $this->tasks()->where('status', '!=', TaskStatus::Cancelled)
            ->selectRaw('count(*) as total, sum(case when status = ? then 1 else 0 end) as done', [TaskStatus::Done->value])
            ->first();

        $total = (int) ($counts?->getAttribute('total') ?? 0);

        return $total === 0 ? null : (int) floor(100 * (int) $counts->getAttribute('done') / $total);
    }

    /**
     * @param  Builder<Project>  $query
     */
    public function scopeOverdue(Builder $query): void
    {
        $query->whereIn('status', [ProjectStatus::Planned, ProjectStatus::Active, ProjectStatus::OnHold])
            ->whereDate('due_on', '<', now()->toDateString());
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function manager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_user_id');
    }

    /**
     * @return HasMany<ProjectMilestone, $this>
     */
    public function milestones(): HasMany
    {
        return $this->hasMany(ProjectMilestone::class)->orderBy('position')->orderBy('id');
    }

    /**
     * @return HasMany<ProjectTask, $this>
     */
    public function tasks(): HasMany
    {
        return $this->hasMany(ProjectTask::class);
    }
}

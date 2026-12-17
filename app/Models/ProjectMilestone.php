<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use App\Concerns\RecordsAuditTrail;
use App\Enums\InvoiceStatus;
use Database\Factories\ProjectMilestoneFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A project milestone. Once completed, a milestone with an amount can be
 * invoiced once (Projects::invoiceMilestone).
 */
#[Fillable(['organization_id', 'workspace_id', 'project_id', 'name', 'due_on', 'amount', 'position', 'completed_at', 'completed_by_user_id', 'invoice_id'])]
class ProjectMilestone extends Model
{
    /** @use HasFactory<ProjectMilestoneFactory> */
    use BelongsToOrganization, BelongsToWorkspace, HasFactory, RecordsAuditTrail;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'due_on' => 'date',
            'amount' => 'decimal:2',
            'position' => 'integer',
            'completed_at' => 'datetime',
        ];
    }

    /**
     * A milestone belongs to its project's client.
     */
    protected static function booted(): void
    {
        static::creating(function (ProjectMilestone $milestone): void {
            $milestone->workspace_id = Project::query()->whereKey($milestone->project_id)->value('workspace_id');
        });
    }

    public function isCompleted(): bool
    {
        return $this->completed_at !== null;
    }

    public function isOverdue(): bool
    {
        return ! $this->isCompleted() && $this->due_on !== null && $this->due_on->endOfDay()->isPast();
    }

    /**
     * Invoiced by an invoice that still counts (a voided one does not).
     */
    public function isInvoiced(): bool
    {
        return $this->invoice !== null && $this->invoice->status !== InvoiceStatus::Void;
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * @return BelongsTo<Invoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function completedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by_user_id');
    }

    /**
     * @return HasMany<ProjectTask, $this>
     */
    public function tasks(): HasMany
    {
        return $this->hasMany(ProjectTask::class);
    }
}

<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use App\Enums\WorkflowRunStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One lead's way through a workflow: the next step to take, when, and what
 * each step did (`history`).
 *
 * @property list<array{step: int|null, at: string, note: string}> $history
 */
#[Fillable(['organization_id', 'workspace_id', 'workflow_id', 'lead_id', 'status', 'step', 'next_run_at', 'history', 'end_reason', 'started_at', 'finished_at'])]
class WorkflowRun extends Model
{
    use BelongsToOrganization, BelongsToWorkspace;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => WorkflowRunStatus::class,
            'step' => 'integer',
            'next_run_at' => 'datetime',
            'history' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Workflow, $this>
     */
    public function workflow(): BelongsTo
    {
        return $this->belongsTo(Workflow::class);
    }

    /**
     * @return BelongsTo<Lead, $this>
     */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    /**
     * @return HasMany<MarketingMessage, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(MarketingMessage::class);
    }
}

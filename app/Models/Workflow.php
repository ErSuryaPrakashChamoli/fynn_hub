<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use App\Concerns\RecordsAuditTrail;
use App\Enums\WorkflowStatus;
use App\Enums\WorkflowTrigger;
use Database\Factories\WorkflowFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An automated journey for a client's leads: started by an event (a new
 * lead, a step reached, an outcome), for leads matching the entry rules,
 * then a list of steps (wait, send a message, check a condition, notify the
 * team). A lead goes through a workflow once; it leaves early when it
 * matches the exit rules. The steps are fixed once the workflow is
 * activated, so every run follows the same definition.
 *
 * @property list<array<string, mixed>> $steps
 */
#[Fillable(['organization_id', 'workspace_id', 'name', 'description', 'trigger', 'trigger_value', 'entry_rules', 'exit_rules', 'steps', 'status', 'created_by_user_id'])]
class Workflow extends Model
{
    /** @use HasFactory<WorkflowFactory> */
    use BelongsToOrganization, BelongsToWorkspace, HasFactory, RecordsAuditTrail;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'trigger' => WorkflowTrigger::class,
            'entry_rules' => 'array',
            'exit_rules' => 'array',
            'steps' => 'array',
            'status' => WorkflowStatus::class,
            'activated_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<WorkflowRun, $this>
     */
    public function runs(): HasMany
    {
        return $this->hasMany(WorkflowRun::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}

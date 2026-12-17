<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\RecordsAuditTrail;
use Database\Factories\TimeEntryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Time a member spent on a day: for a client (the workspace), optionally
 * on one of its deliverables, or on the organization itself when no client
 * is named. `hourly_cost` is the member's cost rate when the time was
 * logged, in `cost_currency`, so later rate changes leave past costs as
 * they were; it is empty while the member has no rate.
 */
#[Fillable([
    'organization_id', 'workspace_id', 'user_id', 'deliverable_id', 'project_id', 'worked_on', 'minutes', 'description', 'billable',
    'hourly_cost', 'cost_currency',
])]
class TimeEntry extends Model
{
    /** @use HasFactory<TimeEntryFactory> */
    use BelongsToOrganization, HasFactory, RecordsAuditTrail;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'worked_on' => 'date',
            'minutes' => 'integer',
            'billable' => 'boolean',
            'hourly_cost' => 'decimal:2',
        ];
    }

    /**
     * The audit trail names an entry by its member, day and length.
     *
     * @return Attribute<string, never>
     */
    protected function name(): Attribute
    {
        return Attribute::get(fn (): string => trim(($this->user?->name ?? 'Member').', '.$this->worked_on?->format('d M Y').', '.self::duration((int) $this->minutes)));
    }

    /**
     * Minutes as hours and minutes: 90 is "1:30".
     */
    public static function duration(int $minutes): string
    {
        return intdiv($minutes, 60).':'.str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Workspace, $this>
     */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /**
     * @return BelongsTo<Deliverable, $this>
     */
    public function deliverable(): BelongsTo
    {
        return $this->belongsTo(Deliverable::class);
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}

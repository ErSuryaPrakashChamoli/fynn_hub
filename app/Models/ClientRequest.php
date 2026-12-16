<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use App\Enums\RequestCategory;
use App\Enums\RequestPriority;
use App\Enums\RequestStatus;
use Database\Factories\ClientRequestFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A request or escalation from a client, raised in the client portal or
 * logged by the agency. Changed only through ClientRequestDesk, which keeps
 * the timestamps, audit trail and notifications consistent.
 */
#[Fillable([
    'organization_id', 'workspace_id', 'category', 'subject', 'description', 'priority', 'status', 'raised_by_user_id',
    'assigned_to_user_id', 'due_at', 'respond_by_at', 'first_response_at', 'resolved_at', 'closed_at', 'escalated_at', 'escalation_reason',
])]
class ClientRequest extends Model
{
    /** @use HasFactory<ClientRequestFactory> */
    use BelongsToOrganization, BelongsToWorkspace, HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'category' => RequestCategory::class,
            'priority' => RequestPriority::class,
            'status' => RequestStatus::class,
            'due_at' => 'datetime',
            'respond_by_at' => 'datetime',
            'first_response_at' => 'datetime',
            'resolved_at' => 'datetime',
            'closed_at' => 'datetime',
            'escalated_at' => 'datetime',
        ];
    }

    /**
     * A short reference shown to clients and staff, such as REQ-42.
     */
    public function reference(): string
    {
        return 'REQ-'.$this->getKey();
    }

    public function isOverdue(): bool
    {
        return $this->status->isOpen() && $this->due_at !== null && $this->due_at->isPast();
    }

    /**
     * The agreed response time has passed with no answer from the agency yet.
     */
    public function isResponseOverdue(): bool
    {
        return $this->status->isOpen() && $this->first_response_at === null && $this->respond_by_at !== null && $this->respond_by_at->isPast();
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeOpen(Builder $query): void
    {
        $query->whereIn('status', RequestStatus::open());
    }

    /**
     * Open requests still waiting for the agency's first answer past the
     * response time agreed with the client.
     *
     * @param  Builder<self>  $query
     */
    public function scopeResponseOverdue(Builder $query): void
    {
        $query->whereIn('status', RequestStatus::open())
            ->whereNull('first_response_at')
            ->where('respond_by_at', '<', now());
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function raisedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'raised_by_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to_user_id');
    }

    /**
     * @return HasMany<ClientRequestComment, $this>
     */
    public function comments(): HasMany
    {
        return $this->hasMany(ClientRequestComment::class);
    }
}

<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\RecordsAuditTrail;
use App\Enums\ProposalStatus;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Database\Factories\ProposalFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A priced proposal to a prospect, or to an existing client for more work.
 * Monthly lines name a catalogue service and become service agreements
 * once accepted; one-time lines become a draft invoice. Amounts exclude
 * tax. A sent proposal is fixed: it is answered (through its emailed link
 * or recorded by staff), withdrawn, or copied into a new draft.
 *
 * The workspace is the client: set for a proposal to a client, and when a
 * prospect with proposals is won. The address it was sent to is encrypted.
 */
#[Fillable([
    'organization_id', 'workspace_id', 'prospect_id', 'title', 'status', 'currency', 'valid_until', 'starts_on', 'introduction', 'terms',
    'monthly_total', 'one_time_total', 'sent_at', 'sent_to', 'sent_by_user_id', 'responded_at', 'accepted_by_name', 'response_note',
    'response_ip', 'recorded_by_user_id', 'created_by_user_id',
])]
#[Hidden(['sent_to', 'response_ip'])]
class Proposal extends Model
{
    /** @use HasFactory<ProposalFactory> */
    use BelongsToOrganization, HasFactory, RecordsAuditTrail;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ProposalStatus::class,
            'valid_until' => 'date',
            'starts_on' => 'date',
            'monthly_total' => 'decimal:2',
            'one_time_total' => 'decimal:2',
            'sent_at' => 'datetime',
            'sent_to' => 'encrypted',
            'responded_at' => 'datetime',
        ];
    }

    /**
     * The audit trail names a proposal by its title.
     *
     * @return Attribute<string, never>
     */
    protected function name(): Attribute
    {
        return Attribute::get(fn (): string => (string) $this->title);
    }

    public function isEditable(): bool
    {
        return $this->status === ProposalStatus::Draft;
    }

    /**
     * Sent, unanswered, and past the day it is valid until in the
     * organization's calendar.
     */
    public function isExpired(): bool
    {
        return $this->status === ProposalStatus::Sent
            && $this->valid_until !== null
            && $this->valid_until->toDateString() < CarbonImmutable::today(TenantContext::timezone())->toDateString();
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeExpired(Builder $query): void
    {
        $query->where('status', ProposalStatus::Sent)
            ->whereDate('valid_until', '<', CarbonImmutable::today(TenantContext::timezone())->toDateString());
    }

    /**
     * Who the proposal is for: the client's name, else the prospect's
     * company.
     */
    public function clientName(): string
    {
        return (string) ($this->workspace?->legal_name ?: $this->workspace?->name ?: $this->prospect?->company_name);
    }

    /**
     * The client the proposal is for, directly or through its won prospect.
     */
    public function clientWorkspace(): ?Workspace
    {
        return $this->workspace ?? $this->prospect?->workspace;
    }

    /**
     * @return HasMany<ProposalLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(ProposalLine::class)->orderBy('position')->orderBy('id');
    }

    /**
     * @return BelongsTo<Workspace, $this>
     */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /**
     * @return BelongsTo<Prospect, $this>
     */
    public function prospect(): BelongsTo
    {
        return $this->belongsTo(Prospect::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function sentBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}

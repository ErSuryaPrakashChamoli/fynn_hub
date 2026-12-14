<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\RecordsAuditTrail;
use App\Enums\ProspectLostReason;
use App\Enums\ProspectSource;
use App\Enums\ProspectStage;
use Database\Factories\ProspectFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A company the agency hopes to sign as a client. Not a lead (a client's
 * customer) and not a client (a workspace): winning a prospect creates
 * the client workspace. Contact email and phone are encrypted.
 */
#[Fillable([
    'organization_id', 'company_name', 'contact_name', 'contact_designation', 'contact_email', 'contact_phone', 'industry',
    'website_url', 'source', 'stage', 'estimated_monthly_value', 'services_of_interest', 'owner_user_id', 'next_follow_up_at',
    'expected_close_on', 'notes', 'stage_changed_at', 'lost_reason', 'lost_note', 'won_at', 'lost_at', 'workspace_id',
])]
#[Hidden(['contact_email', 'contact_phone'])]
class Prospect extends Model
{
    /** @use HasFactory<ProspectFactory> */
    use BelongsToOrganization, HasFactory, RecordsAuditTrail;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'contact_email' => 'encrypted',
            'contact_phone' => 'encrypted',
            'source' => ProspectSource::class,
            'stage' => ProspectStage::class,
            'estimated_monthly_value' => 'decimal:2',
            'services_of_interest' => 'array',
            'next_follow_up_at' => 'datetime',
            'expected_close_on' => 'date',
            'stage_changed_at' => 'datetime',
            'lost_reason' => ProspectLostReason::class,
            'won_at' => 'datetime',
            'lost_at' => 'datetime',
        ];
    }

    /**
     * The audit trail names a prospect by its company.
     *
     * @return Attribute<string, never>
     */
    protected function name(): Attribute
    {
        return Attribute::get(fn (): string => (string) $this->company_name);
    }

    /**
     * Expected monthly value weighted by the stage's win probability.
     */
    public function weightedValue(): float
    {
        return round((float) $this->estimated_monthly_value * $this->stage->probability() / 100, 2);
    }

    public function isFollowUpDue(): bool
    {
        return $this->stage->isOpen() && $this->next_follow_up_at !== null && $this->next_follow_up_at->isPast();
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeOpen(Builder $query): void
    {
        $query->whereIn('stage', ProspectStage::open());
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    /**
     * The client workspace created when the prospect was won.
     *
     * @return BelongsTo<Workspace, $this>
     */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /**
     * @return HasMany<ClientActivity, $this>
     */
    public function activities(): HasMany
    {
        return $this->hasMany(ClientActivity::class);
    }

    /**
     * @return HasMany<ClientDocument, $this>
     */
    public function documents(): HasMany
    {
        return $this->hasMany(ClientDocument::class);
    }
}

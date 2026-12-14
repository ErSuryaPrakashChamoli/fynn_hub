<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\RecordsAuditTrail;
use Database\Factories\WorkspaceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * An agency's client, or a direct business's brand or department. Leads,
 * sources and API clients can belong to a workspace; client users are
 * limited to theirs. It also carries the client profile: legal identity,
 * billing details, account manager and onboarding progress.
 */
#[Fillable([
    'organization_id', 'name', 'legal_name', 'tax_id', 'billing_address', 'slug', 'status', 'is_default', 'industry',
    'website_url', 'account_manager_user_id', 'client_since', 'onboarding_completed_at', 'notes',
])]
class Workspace extends Model
{
    /** @use HasFactory<WorkspaceFactory> */
    use BelongsToOrganization, HasFactory, RecordsAuditTrail;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
            'client_since' => 'date',
            'onboarding_completed_at' => 'datetime',
        ];
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    /**
     * @return HasMany<Lead, $this>
     */
    public function leads(): HasMany
    {
        return $this->hasMany(Lead::class);
    }

    /**
     * @return HasMany<LeadSource, $this>
     */
    public function leadSources(): HasMany
    {
        return $this->hasMany(LeadSource::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function accountManager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'account_manager_user_id');
    }

    /**
     * @return HasMany<ClientContact, $this>
     */
    public function contacts(): HasMany
    {
        return $this->hasMany(ClientContact::class);
    }

    /**
     * @return HasMany<Brand, $this>
     */
    public function brands(): HasMany
    {
        return $this->hasMany(Brand::class);
    }

    /**
     * @return HasMany<ClientAccount, $this>
     */
    public function accounts(): HasMany
    {
        return $this->hasMany(ClientAccount::class);
    }

    /**
     * @return HasMany<ClientDocument, $this>
     */
    public function documents(): HasMany
    {
        return $this->hasMany(ClientDocument::class);
    }

    /**
     * @return HasMany<ClientActivity, $this>
     */
    public function activities(): HasMany
    {
        return $this->hasMany(ClientActivity::class);
    }

    /**
     * @return HasMany<ClientRequest, $this>
     */
    public function requests(): HasMany
    {
        return $this->hasMany(ClientRequest::class);
    }

    /**
     * @return HasMany<OnboardingTask, $this>
     */
    public function onboardingTasks(): HasMany
    {
        return $this->hasMany(OnboardingTask::class)->orderBy('sort_order');
    }

    /**
     * @return HasMany<ServiceAgreement, $this>
     */
    public function agreements(): HasMany
    {
        return $this->hasMany(ServiceAgreement::class);
    }

    /**
     * @return HasMany<Deliverable, $this>
     */
    public function deliverables(): HasMany
    {
        return $this->hasMany(Deliverable::class);
    }

    /**
     * @return HasMany<Asset, $this>
     */
    public function assets(): HasMany
    {
        return $this->hasMany(Asset::class);
    }

    /**
     * @return HasMany<ContentItem, $this>
     */
    public function contentItems(): HasMany
    {
        return $this->hasMany(ContentItem::class);
    }

    /**
     * @return HasMany<SocialAccount, $this>
     */
    public function socialAccounts(): HasMany
    {
        return $this->hasMany(SocialAccount::class);
    }

    /**
     * The prospect this client was won from, if any.
     *
     * @return HasOne<Prospect, $this>
     */
    public function prospect(): HasOne
    {
        return $this->hasOne(Prospect::class);
    }

    /**
     * @return BelongsToMany<Membership, $this>
     */
    public function memberships(): BelongsToMany
    {
        return $this->belongsToMany(Membership::class);
    }

    /**
     * @return HasMany<AdAccount, $this>
     */
    public function adAccounts(): HasMany
    {
        return $this->hasMany(AdAccount::class);
    }
}

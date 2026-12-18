<?php

namespace App\Models;

use App\Concerns\RecordsAuditTrail;
use App\Enums\OperatingMode;
use App\Enums\OrganizationStatus;
use App\Enums\Plan;
use App\Enums\SuspensionReason;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Factories\OrganizationFactory;
use Filament\Models\Contracts\HasCurrentTenantLabel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A tenant of FLI: an agency or a direct business. Everything a customer
 * owns hangs off an organization; see App\Concerns\BelongsToOrganization.
 *
 * The has-many relationships below are the inverse side Filament's tenancy
 * needs for each tenant-aware panel resource.
 */
#[Fillable(['name', 'slug', 'operating_mode', 'status', 'plan', 'timezone', 'settings', 'trial_ends_at', 'suspended_at', 'suspension_reason'])]
class Organization extends Model implements HasCurrentTenantLabel
{
    /** @use HasFactory<OrganizationFactory> */
    use HasFactory, RecordsAuditTrail;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'operating_mode' => OperatingMode::class,
            'status' => OrganizationStatus::class,
            'plan' => Plan::class,
            'settings' => 'array',
            'trial_ends_at' => 'datetime',
            'suspended_at' => 'datetime',
            'suspension_reason' => SuspensionReason::class,
        ];
    }

    public function getCurrentTenantLabel(): string
    {
        return $this->operating_mode?->getLabel() ?? 'Organization';
    }

    public function isActive(): bool
    {
        return $this->status === OrganizationStatus::Active;
    }

    /**
     * Whether the local date (in the organization's timezone) is on the
     * organization's holiday calendar (`settings.holidays`, Y-m-d dates).
     */
    public function isHoliday(CarbonInterface $moment): bool
    {
        $date = CarbonImmutable::instance($moment)->setTimezone($this->timezone ?? config('app.timezone'))->toDateString();

        return in_array($date, array_map(strval(...), (array) ($this->settings['holidays'] ?? [])), true);
    }

    /**
     * Leads scoring below this are held for review; null holds none.
     */
    public function reviewQualityThreshold(): ?int
    {
        $threshold = $this->settings['review']['quality_below'] ?? null;

        return is_numeric($threshold) ? (int) $threshold : null;
    }

    /**
     * Whether leads that cannot go to the LMS because of missing or invalid
     * details go to the review queue (on unless switched off).
     */
    public function reviewsDataProblems(): bool
    {
        return (bool) ($this->settings['review']['data_problems'] ?? true);
    }

    public function isAgency(): bool
    {
        return $this->operating_mode === OperatingMode::Agency;
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->where('status', OrganizationStatus::Active);
    }

    /**
     * @return HasMany<Workspace, $this>
     */
    public function workspaces(): HasMany
    {
        return $this->hasMany(Workspace::class);
    }

    /**
     * @return HasOne<Workspace, $this>
     */
    public function defaultWorkspace(): HasOne
    {
        return $this->hasOne(Workspace::class)->where('is_default', true);
    }

    /**
     * @return HasOne<Subscription, $this>
     */
    public function subscription(): HasOne
    {
        return $this->hasOne(Subscription::class);
    }

    /**
     * @return HasMany<Membership, $this>
     */
    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class);
    }

    /**
     * @return BelongsToMany<User, $this, Membership>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'memberships')
            ->using(Membership::class)
            ->withPivot(['id', 'role', 'workspace_access', 'is_active', 'joined_at'])
            ->withTimestamps();
    }

    /**
     * @return HasMany<Invitation, $this>
     */
    public function invitations(): HasMany
    {
        return $this->hasMany(Invitation::class);
    }

    /**
     * @return HasMany<IntegrationConnection, $this>
     */
    public function integrationConnections(): HasMany
    {
        return $this->hasMany(IntegrationConnection::class);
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
     * @return HasMany<LoanProduct, $this>
     */
    public function loanProducts(): HasMany
    {
        return $this->hasMany(LoanProduct::class);
    }

    /**
     * @return HasMany<MetaConnection, $this>
     */
    public function metaConnections(): HasMany
    {
        return $this->hasMany(MetaConnection::class);
    }

    /**
     * @return HasMany<MetaLeadForm, $this>
     */
    public function metaLeadForms(): HasMany
    {
        return $this->hasMany(MetaLeadForm::class);
    }

    /**
     * @return HasMany<ApiClient, $this>
     */
    public function apiClients(): HasMany
    {
        return $this->hasMany(ApiClient::class);
    }

    /**
     * @return HasMany<OutboundDelivery, $this>
     */
    public function outboundDeliveries(): HasMany
    {
        return $this->hasMany(OutboundDelivery::class);
    }

    /**
     * @return HasMany<InboundMessage, $this>
     */
    public function inboundMessages(): HasMany
    {
        return $this->hasMany(InboundMessage::class);
    }

    /**
     * @return HasMany<ReconciliationRun, $this>
     */
    public function reconciliationRuns(): HasMany
    {
        return $this->hasMany(ReconciliationRun::class);
    }

    /**
     * @return HasMany<LmsStatusMapping, $this>
     */
    public function lmsStatusMappings(): HasMany
    {
        return $this->hasMany(LmsStatusMapping::class);
    }

    /**
     * @return HasMany<Alert, $this>
     */
    public function alerts(): HasMany
    {
        return $this->hasMany(Alert::class);
    }

    /**
     * @return HasMany<AuditLog, $this>
     */
    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class);
    }
}

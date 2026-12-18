<?php

namespace App\Models;

use App\Concerns\RecordsAuditTrail;
use App\Enums\OperatingMode;
use App\Enums\OrganizationStatus;
use App\Enums\Plan;
use App\Enums\SuspensionReason;
use App\Services\Distribution\PolicyResolver;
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
     * The organization's working week (`settings.working_hours`): days from
     * 1 (Monday) to 7 (Sunday) and the hours worked on them, in its
     * timezone. Hours ending before they start run past midnight. Null
     * until all of it is set.
     *
     * @return array{days: list<int>, from: string, to: string}|null
     */
    public function workingHours(): ?array
    {
        $hours = (array) ($this->settings['working_hours'] ?? []);
        $days = array_values(array_intersect([1, 2, 3, 4, 5, 6, 7], array_map(intval(...), (array) ($hours['days'] ?? []))));
        $from = PolicyResolver::minutes($hours['from'] ?? null);
        $to = PolicyResolver::minutes($hours['to'] ?? null);

        return $days === [] || $from === null || $to === null || $from === $to ? null : ['days' => $days, 'from' => $hours['from'], 'to' => $hours['to']];
    }

    /**
     * Whether the organization works on the local date: one of its working
     * days (or of `$unlessSet` while it has set none) and not a holiday.
     *
     * @param  list<int>  $unlessSet
     */
    public function isWorkingDay(CarbonInterface $moment, array $unlessSet = [1, 2, 3, 4, 5, 6, 7]): bool
    {
        $local = CarbonImmutable::instance($moment)->setTimezone($this->timezone ?? config('app.timezone'));

        return in_array($local->dayOfWeekIso, $this->workingHours()['days'] ?? $unlessSet, true) && ! $this->isHoliday($local);
    }

    /**
     * The currency of the organization's leads and loans
     * (`settings.currency`), and of its billing until that has its own.
     */
    public function currency(): string
    {
        $currency = $this->settings['currency'] ?? null;

        return is_string($currency) && preg_match('/^[A-Z]{3}$/', $currency) === 1 ? $currency : (string) config('fynnhub.default_currency');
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

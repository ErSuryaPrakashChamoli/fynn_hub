<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use App\Concerns\RecordsAuditTrail;
use App\Enums\AgreementStatus;
use App\Enums\ReportingFrequency;
use Carbon\CarbonInterface;
use Database\Factories\ServiceAgreementFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A service a client bought: package, period, monthly fee, monthly
 * commitments, reporting, service levels, revision policy, team, extra
 * charges and exclusions.
 *
 * `commitments`: list of {kind, quantity} per month.
 * `team`: list of {user_id, role, hours_per_month}.
 * `additional_charges`: list of {description, amount}.
 */
#[Fillable([
    'organization_id', 'workspace_id', 'service_id', 'package_name', 'status', 'starts_on', 'ends_on', 'monthly_fee', 'currency',
    'commitments', 'reporting_frequency', 'response_hours', 'turnaround_days', 'revision_limit', 'team', 'additional_charges',
    'exclusions', 'notes', 'client_document_id', 'created_by_user_id',
])]
class ServiceAgreement extends Model
{
    /** @use HasFactory<ServiceAgreementFactory> */
    use BelongsToOrganization, BelongsToWorkspace, HasFactory, RecordsAuditTrail;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => AgreementStatus::class,
            'starts_on' => 'date',
            'ends_on' => 'date',
            'monthly_fee' => 'decimal:2',
            'commitments' => 'array',
            'reporting_frequency' => ReportingFrequency::class,
            'response_hours' => 'integer',
            'turnaround_days' => 'integer',
            'revision_limit' => 'integer',
            'team' => 'array',
            'additional_charges' => 'array',
        ];
    }

    /**
     * The audit trail names an agreement by its service and package.
     *
     * @return Attribute<string, never>
     */
    protected function name(): Attribute
    {
        return Attribute::get(fn (): string => trim(($this->service?->name ?? 'Service').' '.($this->package_name ?? '')));
    }

    /**
     * Whether the agreement covers any day of the month starting at $month.
     */
    public function coversMonth(CarbonInterface $month): bool
    {
        return $this->starts_on->lte($month->copy()->endOfMonth())
            && ($this->ends_on === null || $this->ends_on->gte($month->copy()->startOfMonth()));
    }

    /**
     * Monthly quantity committed for each deliverable kind.
     *
     * @return array<string, int>
     */
    public function committedQuantities(): array
    {
        $quantities = [];

        foreach ($this->commitments ?? [] as $commitment) {
            $kind = (string) ($commitment['kind'] ?? '');
            $quantity = (int) ($commitment['quantity'] ?? 0);

            if ($kind !== '' && $quantity > 0) {
                $quantities[$kind] = ($quantities[$kind] ?? 0) + $quantity;
            }
        }

        return $quantities;
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeActiveIn(Builder $query, CarbonInterface $month): void
    {
        $query->where('status', AgreementStatus::Active)
            ->whereDate('starts_on', '<=', $month->copy()->endOfMonth())
            ->where(fn (Builder $query) => $query->whereNull('ends_on')->orWhereDate('ends_on', '>=', $month->copy()->startOfMonth()));
    }

    /**
     * @return BelongsTo<Service, $this>
     */
    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    /**
     * The signed contract or agreement document, if recorded.
     *
     * @return BelongsTo<ClientDocument, $this>
     */
    public function contract(): BelongsTo
    {
        return $this->belongsTo(ClientDocument::class, 'client_document_id');
    }

    /**
     * @return HasMany<Deliverable, $this>
     */
    public function deliverables(): HasMany
    {
        return $this->hasMany(Deliverable::class);
    }
}

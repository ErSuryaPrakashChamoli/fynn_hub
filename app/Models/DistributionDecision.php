<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Enums\DecisionOutcome;
use App\Enums\DistributionStrategy;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One routing step for a lead, with the candidates considered and the
 * LMS's answer. `candidates` holds, per employee: id, name, capacity,
 * factor values, score (S), adjusted score (A) and probability (P).
 */
#[Fillable(['organization_id', 'lead_id', 'distribution_policy_id', 'distribution_policy_version_id', 'attempt', 'strategy', 'outcome', 'requested_lms_employee_id', 'requested_employee_name', 'probability', 'candidates', 'reason', 'confirmed_lms_employee_id', 'decided_at', 'resolved_at'])]
class DistributionDecision extends Model
{
    use BelongsToOrganization;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'strategy' => DistributionStrategy::class,
            'outcome' => DecisionOutcome::class,
            'probability' => 'float',
            'candidates' => 'array',
            'decided_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Lead, $this>
     */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    /**
     * @return BelongsTo<DistributionPolicy, $this>
     */
    public function policy(): BelongsTo
    {
        return $this->belongsTo(DistributionPolicy::class, 'distribution_policy_id');
    }

    /**
     * @return BelongsTo<DistributionPolicyVersion, $this>
     */
    public function policyVersion(): BelongsTo
    {
        return $this->belongsTo(DistributionPolicyVersion::class, 'distribution_policy_version_id');
    }

    /**
     * @return HasOne<LeadPoolEntry, $this>
     */
    public function poolEntry(): HasOne
    {
        return $this->hasOne(LeadPoolEntry::class);
    }
}

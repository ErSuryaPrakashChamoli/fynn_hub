<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Enums\PoolEntryStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A lead published to a pool until someone claims it or the window ends.
 */
#[Fillable(['organization_id', 'lead_id', 'distribution_decision_id', 'pool', 'status', 'opened_at', 'expires_at', 'claimed_by_lms_employee_id', 'claimed_at', 'closed_at'])]
class LeadPoolEntry extends Model
{
    use BelongsToOrganization;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => PoolEntryStatus::class,
            'opened_at' => 'datetime',
            'expires_at' => 'datetime',
            'claimed_at' => 'datetime',
            'closed_at' => 'datetime',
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
     * @return BelongsTo<DistributionDecision, $this>
     */
    public function decision(): BelongsTo
    {
        return $this->belongsTo(DistributionDecision::class, 'distribution_decision_id');
    }
}

<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * FynnHub's mirror of the lead's state in FYNN-ON, built from LMS events and
 * reconciliation. The LMS stays the source of truth.
 */
#[Fillable([
    'lead_id', 'lms_record_type', 'lms_record_id', 'lms_lead_id', 'lms_application_id', 'last_sequence',
    'record_status', 'follow_up_status', 'eligibility_status', 'journey_status', 'underwriting_status',
    'disbursal_status', 'assignee_lms_id', 'assignee_name', 'manager_name', 'team_leader_name', 'caller_name',
    'lender', 'approved_amount', 'approved_at', 'disbursed_amount', 'disbursed_at', 'last_follow_up_at',
    'last_event_type', 'last_event_at', 'synced_at',
])]
class LeadLmsState extends Model
{
    use BelongsToOrganization;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'last_sequence' => 'integer',
            'approved_amount' => 'decimal:2',
            'approved_at' => 'datetime',
            'disbursed_amount' => 'decimal:2',
            'disbursed_at' => 'datetime',
            'last_follow_up_at' => 'datetime',
            'last_event_at' => 'datetime',
            'synced_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Lead, $this>
     */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }
}

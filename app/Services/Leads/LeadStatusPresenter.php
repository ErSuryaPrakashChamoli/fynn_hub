<?php

namespace App\Services\Leads;

use App\Models\Lead;
use App\Models\LeadStatusChange;
use App\Services\Distribution\DistributionPolicy;

/**
 * The status view of a lead that other systems (the website admin, partners)
 * may see. It carries identifiers, statuses, assignee names and amounts, and
 * never the customer's contact details or internal LMS data such as
 * employee IDs, phone numbers or notes.
 */
class LeadStatusPresenter
{
    /**
     * @return array<string, mixed>
     */
    public function present(Lead $lead, bool $withHistory = true): array
    {
        $lead->loadMissing(['product', 'source', 'lmsState']);
        $state = $lead->lmsState;

        $data = [
            'central_lead_id' => $lead->central_lead_id,
            'fynnhub_reference' => $lead->reference,
            'website_lead_id' => $lead->website_lead_id,
            'external_source_id' => $lead->external_source_id,
            'source' => $lead->source->code,
            'channel' => $lead->channel->value,
            'product' => $lead->product === null ? null : ['code' => $lead->product->code, 'name' => $lead->product->name],
            'received_at' => $lead->received_at->toIso8601String(),
            'submissions' => $lead->submissions_count,
            'distribution' => [
                'status' => $lead->distribution_status->value,
                'label' => $lead->distribution_status->getLabel(),
                'reason' => DistributionPolicy::reasonLabel($lead->distribution_reason),
                'lms_accepted_at' => $lead->lms_accepted_at?->toIso8601String(),
            ],
            'lms' => [
                'record_type' => $lead->lms_record_type,
                'record_id' => $lead->lms_record_id,
                'lead_id' => $state?->lms_lead_id,
                'application_id' => $state?->lms_application_id,
                'milestone' => $lead->lms_milestone?->value,
                'milestone_label' => $lead->lms_milestone?->getLabel(),
                'outcome' => $lead->lms_outcome?->value,
                'outcome_label' => $lead->lms_outcome?->getLabel(),
                'status_label' => $lead->lms_status_label,
                'assigned_to' => $state?->assignee_name,
                'manager' => $state?->manager_name,
                'team_leader' => $state?->team_leader_name,
                'caller' => $state?->caller_name,
                'lender' => $state?->lender,
                'approved_amount' => $state?->approved_amount === null ? null : (float) $state->approved_amount,
                'approved_at' => $state?->approved_at?->toIso8601String(),
                'disbursed_amount' => $state?->disbursed_amount === null ? null : (float) $state->disbursed_amount,
                'disbursed_at' => $state?->disbursed_at?->toIso8601String(),
                'last_synced_at' => $lead->lms_synced_at?->toIso8601String(),
            ],
            'updated_at' => $lead->updated_at?->toIso8601String(),
        ];

        if ($withHistory) {
            $data['history'] = $lead->statusChanges()
                ->orderBy('occurred_at')
                ->orderBy('id')
                ->get()
                ->map(fn (LeadStatusChange $change): array => [
                    'kind' => $change->kind->value,
                    'status' => $change->to_value,
                    'label' => $change->label,
                    'occurred_at' => $change->occurred_at->toIso8601String(),
                ])
                ->all();
        }

        return $data;
    }
}

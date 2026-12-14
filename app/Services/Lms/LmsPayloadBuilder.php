<?php

namespace App\Services\Lms;

use App\Enums\DecisionOutcome;
use App\Models\Lead;
use App\Models\LeadAttribution;
use App\Models\LeadSubmission;

/**
 * Builds the body of `POST /api/fynnhub/v1/leads` for FYNN-ON (contract v1,
 * docs/api/openapi.yaml "LmsLeadCreate"). `data` uses the LMS's own Customer
 * Data keys, so the LMS can store it without remapping.
 */
class LmsPayloadBuilder
{
    /**
     * @return array<string, mixed>
     */
    public function build(Lead $lead): array
    {
        $lead->loadMissing(['contact', 'product', 'source', 'firstAttribution']);

        /** @var LeadSubmission|null $firstSubmission */
        $firstSubmission = $lead->submissions()->oldest('id')->first();
        $attribution = $lead->firstAttribution;
        $product = $lead->product;

        return [
            'schema_version' => '1',
            'central_lead_id' => $lead->central_lead_id,
            'fynnhub_reference' => $lead->reference,
            'source' => [
                'code' => $lead->source->code,
                'name' => $lead->source->name,
                'channel' => $lead->channel->value,
                'form_type' => $firstSubmission?->form_type,
                'form_name' => $firstSubmission?->form_name,
                'external_id' => $lead->external_source_id,
            ],
            'data' => [
                'customer_name' => $lead->customer_name,
                'mobile_number' => $lead->contact->mobile,
                'email' => $lead->contact->email,
                'current_location' => $lead->city ?? $lead->state,
                'salary' => $lead->monthly_income === null ? null : (float) $lead->monthly_income,
                'company_name' => $lead->company_name ?? $lead->business_name,
                'product_type' => $product?->lms_code,
            ],
            'loan' => [
                'product_code' => $product?->code,
                'product_name' => $lead->product_name ?? $product?->name,
                'loan_applied' => $product?->lms_code,
                'requested_amount' => $lead->requested_amount === null ? null : (float) $lead->requested_amount,
            ],
            'customer' => [
                'city' => $lead->city,
                'state' => $lead->state,
                'pincode' => $lead->pincode,
                'employment_type' => $lead->employment_type,
                'business_name' => $lead->business_name,
                'mobile_verified' => (bool) ($lead->extra['mobile_verified'] ?? false),
            ],
            'attribution' => $this->attribution($attribution),
            'assignment' => $this->assignment($lead),
            'notes' => $firstSubmission?->payload['message'] ?? null,
            'submitted_at' => $lead->source_created_at?->toIso8601String(),
            'received_at' => $lead->received_at->toIso8601String(),
        ];
    }

    /**
     * How FLI wants the lead assigned (contract L7): `lms` (the LMS's own
     * rules), `requested` (this employee, to be confirmed or refused in the
     * response) or `pool` (keep it unassigned while employees claim it).
     *
     * @return array<string, mixed>
     */
    private function assignment(Lead $lead): array
    {
        $decision = $lead->distributionDecisions()->latest('id')->first();

        return match (true) {
            $decision?->outcome === DecisionOutcome::Requested && $decision->requested_lms_employee_id !== null => [
                'mode' => 'requested',
                'requested_lms_employee_id' => $decision->requested_lms_employee_id,
                'decision_id' => (string) $decision->getKey(),
                'strategy' => $decision->strategy->value,
            ],
            $decision?->outcome === DecisionOutcome::Pooled => [
                'mode' => 'pool',
                'pool_expires_at' => $decision->poolEntry?->expires_at?->toIso8601String(),
                'decision_id' => (string) $decision->getKey(),
                'strategy' => $decision->strategy->value,
            ],
            default => ['mode' => 'lms'],
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function attribution(?LeadAttribution $attribution): array
    {
        if ($attribution === null) {
            return [];
        }

        return array_filter($attribution->only([
            'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'page_url', 'referrer',
            'platform', 'campaign_id', 'campaign_name', 'adset_id', 'adset_name', 'ad_id', 'ad_name',
            'form_id', 'form_name',
        ]), fn (mixed $value): bool => $value !== null && $value !== '');
    }
}

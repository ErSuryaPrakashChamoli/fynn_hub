<?php

namespace App\Services\Distribution;

use App\Models\Lead;
use App\Models\LeadSource;

/**
 * Decides whether a lead may be sent to the LMS. FynnHub only decides
 * whether to deliver; who works the lead is decided by the LMS.
 */
class DistributionPolicy
{
    /**
     * @var array<string, string>
     */
    public const array Reasons = [
        'source_not_distributed' => 'Leads from this source are not sent to the LMS',
        'no_valid_mobile' => 'No valid Indian mobile number',
        'no_name' => 'No customer name',
        'form_type_not_distributed' => 'This form type is not sent to the LMS',
    ];

    public function evaluate(Lead $lead, LeadSource $source, ?string $formType): DistributionDecision
    {
        if (! $source->distribute_to_lms) {
            return DistributionDecision::notDistributable('source_not_distributed');
        }

        $allowedFormTypes = $source->setting('distributable_form_types');

        if (is_array($allowedFormTypes) && $formType !== null && ! in_array($formType, $allowedFormTypes, true)) {
            return DistributionDecision::notDistributable('form_type_not_distributed');
        }

        if ($lead->contact?->mobile_hash === null) {
            return DistributionDecision::notDistributable('no_valid_mobile');
        }

        if (blank($lead->customer_name)) {
            return DistributionDecision::notDistributable('no_name');
        }

        return DistributionDecision::eligible();
    }

    public static function reasonLabel(?string $reason): ?string
    {
        return $reason === null ? null : (self::Reasons[$reason] ?? $reason);
    }
}

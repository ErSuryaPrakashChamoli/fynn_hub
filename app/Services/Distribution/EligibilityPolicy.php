<?php

namespace App\Services\Distribution;

use App\Enums\ConsentChannel;
use App\Enums\ConsentPurpose;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Services\Consent\ConsentLedger;

/**
 * Decides whether a lead may be sent to the LMS: the source and form type
 * must be distributed, and the person must be reachable (valid mobile, a
 * name) and must not have refused to be contacted. Who works the lead is
 * decided later (DistributionEngine and the LMS).
 */
class EligibilityPolicy
{
    /**
     * @var array<string, string>
     */
    public const array Reasons = [
        'source_not_distributed' => 'Leads from this source are not sent to the LMS',
        'no_valid_mobile' => 'No valid Indian mobile number',
        'no_name' => 'No customer name',
        'form_type_not_distributed' => 'This form type is not sent to the LMS',
        'no_consent' => 'The customer refused or withdrew consent to be contacted',
        'rejected_in_review' => 'Rejected in review',
    ];

    public function __construct(private ConsentLedger $consents) {}

    /**
     * With `$consentOverridden`, a reviewer has decided to send the lead
     * despite a recorded refusal (for example, the customer called back).
     */
    public function evaluate(Lead $lead, LeadSource $source, ?string $formType, bool $consentOverridden = false): EligibilityResult
    {
        if (! $source->distribute_to_lms) {
            return EligibilityResult::notDistributable('source_not_distributed');
        }

        $allowedFormTypes = $source->setting('distributable_form_types');

        if (is_array($allowedFormTypes) && $formType !== null && ! in_array($formType, $allowedFormTypes, true)) {
            return EligibilityResult::notDistributable('form_type_not_distributed');
        }

        if ($lead->contact?->mobile_hash === null) {
            return EligibilityResult::notDistributable('no_valid_mobile');
        }

        if (blank($lead->customer_name)) {
            return EligibilityResult::notDistributable('no_name');
        }

        if (! $consentOverridden && $this->consents->refuses($lead->contact_id, ConsentPurpose::LeadContact, ConsentChannel::Call)) {
            return EligibilityResult::notDistributable('no_consent');
        }

        return EligibilityResult::eligible();
    }

    public static function reasonLabel(?string $reason): ?string
    {
        return $reason === null ? null : (self::Reasons[$reason] ?? $reason);
    }
}

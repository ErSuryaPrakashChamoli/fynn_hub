<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * What a person agreed to. Contact about their own enquiry is separate from
 * marketing: refusing marketing never stops a lead from being worked.
 * Sharing with ad platforms is a third, separate answer: only a lead whose
 * latest answer is yes has its progress reported to GA4 or Meta.
 */
enum ConsentPurpose: string implements HasLabel
{
    case LeadContact = 'lead_contact';
    case Marketing = 'marketing';
    case AdMeasurement = 'ad_measurement';

    public function getLabel(): string
    {
        return match ($this) {
            self::LeadContact => 'Contact about the enquiry',
            self::Marketing => 'Marketing messages',
            self::AdMeasurement => 'Sharing with ad platforms to measure ads',
        };
    }
}

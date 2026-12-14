<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * What a person agreed to. Contact about their own enquiry is separate from
 * marketing: refusing marketing never stops a lead from being worked.
 */
enum ConsentPurpose: string implements HasLabel
{
    case LeadContact = 'lead_contact';
    case Marketing = 'marketing';

    public function getLabel(): string
    {
        return match ($this) {
            self::LeadContact => 'Contact about the enquiry',
            self::Marketing => 'Marketing messages',
        };
    }
}

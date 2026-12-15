<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Why a message is sent, which decides the consent it needs: marketing
 * needs a "yes" to marketing; a service message about the person's own
 * enquiry needs only that they did not refuse contact.
 */
enum MessagePurpose: string implements HasLabel
{
    case Marketing = 'marketing';
    case Service = 'service';

    public function getLabel(): string
    {
        return match ($this) {
            self::Marketing => 'Marketing',
            self::Service => 'Service',
        };
    }

    public function consentPurpose(): ConsentPurpose
    {
        return match ($this) {
            self::Marketing => ConsentPurpose::Marketing,
            self::Service => ConsentPurpose::LeadContact,
        };
    }
}

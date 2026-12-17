<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * The category Meta approved a WhatsApp template in. Marketing templates
 * carry offers; utility templates are about something the person asked
 * for, and Meta moves promotional ones into Marketing.
 */
enum WhatsAppCategory: string implements HasLabel
{
    case Marketing = 'marketing';
    case Utility = 'utility';

    public function getLabel(): string
    {
        return match ($this) {
            self::Marketing => 'Marketing',
            self::Utility => 'Utility',
        };
    }

    /**
     * Marketing messages go only through marketing templates; messages
     * about the person's own enquiry through utility templates.
     */
    public function fits(MessagePurpose $purpose): bool
    {
        return ($this === self::Marketing) === ($purpose === MessagePurpose::Marketing);
    }
}

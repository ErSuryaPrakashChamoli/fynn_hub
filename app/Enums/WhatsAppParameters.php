<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * How an approved WhatsApp template writes its variables: by name
 * ({{first_name}}, the same names as FLI's merge fields) or by number
 * ({{1}}, {{2}}, filled in the order the merge fields first appear).
 */
enum WhatsAppParameters: string implements HasLabel
{
    case Named = 'named';
    case Positional = 'positional';

    public function getLabel(): string
    {
        return match ($this) {
            self::Named => 'Named, such as {{first_name}}',
            self::Positional => 'Numbered, such as {{1}}',
        };
    }
}

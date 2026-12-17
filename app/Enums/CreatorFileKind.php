<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * What a file of creator work is: an attachment of a campaign brief, a
 * draft a creator sent for approval, or evidence of an audience report.
 */
enum CreatorFileKind: string implements HasLabel
{
    case Brief = 'brief';
    case Draft = 'draft';
    case Audience = 'audience';

    public function getLabel(): string
    {
        return match ($this) {
            self::Brief => 'Brief attachment',
            self::Draft => 'Draft',
            self::Audience => 'Audience evidence',
        };
    }
}

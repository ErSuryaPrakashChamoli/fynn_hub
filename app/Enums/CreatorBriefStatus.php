<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Where a campaign's creator brief stands: written but not yet approved,
 * or approved and ready to send. Any change makes it a draft again.
 */
enum CreatorBriefStatus: string implements HasColor, HasLabel
{
    case Draft = 'draft';
    case Approved = 'approved';

    public function getLabel(): string
    {
        return match ($this) {
            self::Draft => 'Waiting for approval',
            self::Approved => 'Approved',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Draft => 'warning',
            self::Approved => 'success',
        };
    }
}

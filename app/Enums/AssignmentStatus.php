<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Where a lead stands in assignment. Only "confirmed" means the LMS has
 * assigned it to the requested or claiming employee.
 */
enum AssignmentStatus: string implements HasColor, HasLabel
{
    case LeftToLms = 'left_to_lms';
    case Requested = 'requested';
    case Pooled = 'pooled';
    case Claimed = 'claimed';
    case Confirmed = 'confirmed';
    case Unassigned = 'unassigned';

    public function getLabel(): string
    {
        return match ($this) {
            self::LeftToLms => 'LMS assigns',
            self::Requested => 'Awaiting LMS confirmation',
            self::Pooled => 'In pool',
            self::Claimed => 'Claimed, awaiting LMS',
            self::Confirmed => 'Assigned',
            self::Unassigned => 'Needs attention',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Confirmed => 'success',
            self::Requested, self::Pooled, self::Claimed => 'warning',
            self::Unassigned => 'danger',
            self::LeftToLms => 'gray',
        };
    }
}

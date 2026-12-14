<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * What became of one routing decision.
 */
enum DecisionOutcome: string implements HasColor, HasLabel
{
    case LeftToLms = 'left_to_lms';
    case Requested = 'requested';
    case Confirmed = 'confirmed';
    case Rejected = 'rejected';
    case Pooled = 'pooled';
    case Claimed = 'claimed';
    case Expired = 'expired';
    case Unavailable = 'unavailable';
    case NoCandidate = 'no_candidate';
    case Overridden = 'overridden';

    public function getLabel(): string
    {
        return match ($this) {
            self::LeftToLms => 'Left to the LMS',
            self::Requested => 'Assignment requested',
            self::Confirmed => 'Confirmed by the LMS',
            self::Rejected => 'Refused by the LMS',
            self::Pooled => 'Published to pool',
            self::Claimed => 'Claimed from pool',
            self::Expired => 'Pool claim window expired',
            self::Unavailable => 'Strategy unavailable',
            self::NoCandidate => 'No eligible employee',
            self::Overridden => 'Assigned differently by the LMS',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Confirmed => 'success',
            self::Requested, self::Pooled, self::Claimed => 'warning',
            self::Rejected, self::Expired, self::NoCandidate, self::Unavailable => 'danger',
            default => 'gray',
        };
    }

    /**
     * Still waiting for the LMS or a claimer.
     */
    public function isOpen(): bool
    {
        return in_array($this, [self::Requested, self::Pooled, self::Claimed], true);
    }
}

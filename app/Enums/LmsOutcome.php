<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * A terminal or paused result reported by the LMS. Unlike milestones, an
 * outcome can be set or changed at any time.
 */
enum LmsOutcome: string implements HasColor, HasLabel
{
    case NotInterested = 'not_interested';
    case NotEligible = 'not_eligible';
    case NotApproved = 'not_approved';
    case RejectedByLms = 'rejected_by_lms';
    case Dropped = 'dropped';
    case CarryForward = 'carry_forward';
    case OnHold = 'on_hold';
    case DeletedInLms = 'deleted_in_lms';

    public function getLabel(): string
    {
        return match ($this) {
            self::RejectedByLms => 'Rejected by LMS',
            self::DeletedInLms => 'Deleted in LMS',
            default => str($this->name)->headline()->toString(),
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::CarryForward, self::OnHold => 'warning',
            default => 'danger',
        };
    }
}

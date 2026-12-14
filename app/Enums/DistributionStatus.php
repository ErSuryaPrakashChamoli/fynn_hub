<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Where a lead stands in FynnHub's delivery to the LMS.
 */
enum DistributionStatus: string implements HasColor, HasLabel
{
    case Pending = 'pending';
    case HeldForReview = 'held_for_review';
    case NotDistributable = 'not_distributable';
    case Delivered = 'delivered';
    case DuplicateInLms = 'duplicate_in_lms';
    case RejectedByLms = 'rejected_by_lms';
    case Failed = 'failed';

    public function getLabel(): string
    {
        return match ($this) {
            self::Pending => 'Pending delivery',
            self::HeldForReview => 'Held for review',
            self::NotDistributable => 'Not distributable',
            self::Delivered => 'Accepted by LMS',
            self::DuplicateInLms => 'Already in LMS',
            self::RejectedByLms => 'Rejected by LMS',
            self::Failed => 'Delivery failed',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Pending, self::HeldForReview => 'warning',
            self::NotDistributable => 'gray',
            self::Delivered => 'success',
            self::DuplicateInLms => 'info',
            self::RejectedByLms, self::Failed => 'danger',
        };
    }
}

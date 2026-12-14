<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Why a lead was put in the review queue. The first two hold a lead that
 * could otherwise go to the LMS; the last two flag one that cannot until
 * someone corrects or approves it.
 */
enum ReviewReason: string implements HasLabel
{
    case SourceRequiresReview = 'source_requires_review';
    case LowQuality = 'low_quality';
    case DataProblem = 'data_problem';
    case NoConsent = 'no_consent';

    public function getLabel(): string
    {
        return match ($this) {
            self::SourceRequiresReview => 'Source requires review',
            self::LowQuality => 'Low quality score',
            self::DataProblem => 'Missing or invalid details',
            self::NoConsent => 'Customer refused or withdrew consent',
        };
    }

    /**
     * Whether the lead itself could go to the LMS and is only held back.
     */
    public function isHold(): bool
    {
        return in_array($this, [self::SourceRequiresReview, self::LowQuality], true);
    }
}

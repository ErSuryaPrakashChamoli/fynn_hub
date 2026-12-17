<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Why the organisation no longer emails an address.
 */
enum SuppressionReason: string implements HasLabel
{
    case HardBounce = 'hard_bounce';
    case RepeatedSoftBounce = 'repeated_soft_bounce';
    case Complaint = 'complaint';
    case Manual = 'manual';

    public function getLabel(): string
    {
        return match ($this) {
            self::HardBounce => 'The address bounced',
            self::RepeatedSoftBounce => 'Bounced again and again',
            self::Complaint => 'Marked our email as spam',
            self::Manual => 'Added by a member',
        };
    }

    /**
     * Whether service messages (not only marketing) stop too. A person who
     * marked marketing as spam still gets messages about their enquiry; an
     * address that does not work gets nothing.
     */
    public function blocksServiceMessages(): bool
    {
        return $this !== self::Complaint;
    }
}

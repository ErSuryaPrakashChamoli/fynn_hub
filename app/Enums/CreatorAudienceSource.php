<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Where a creator's audience figures come from, from least to most
 * trustworthy.
 */
enum CreatorAudienceSource: string implements HasLabel
{
    case CreatorReported = 'creator_reported';
    case InsightsScreenshot = 'insights_screenshot';
    case CheckedByMember = 'checked_by_member';

    public function getLabel(): string
    {
        return match ($this) {
            self::CreatorReported => 'Told by the creator',
            self::InsightsScreenshot => 'Screenshot of platform insights',
            self::CheckedByMember => 'Checked on the platform by a member',
        };
    }
}

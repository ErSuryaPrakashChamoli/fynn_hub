<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum ProspectSource: string implements HasLabel
{
    case Referral = 'referral';
    case Website = 'website';
    case Inbound = 'inbound';
    case Outbound = 'outbound';
    case Event = 'event';
    case Partner = 'partner';
    case SocialMedia = 'social_media';
    case Other = 'other';

    public function getLabel(): string
    {
        return match ($this) {
            self::Inbound => 'Inbound enquiry',
            self::Outbound => 'Outbound outreach',
            self::SocialMedia => 'Social media',
            default => $this->name,
        };
    }
}

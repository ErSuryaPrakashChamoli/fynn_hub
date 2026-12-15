<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * The marketing channel a lead came through. Sent to the LMS as
 * `source_channel`.
 */
enum LeadChannel: string implements HasLabel
{
    case Website = 'website';
    case Facebook = 'facebook';
    case Instagram = 'instagram';
    case GoogleAds = 'google_ads';
    case WhatsApp = 'whatsapp';
    case Referral = 'referral';
    case Dsa = 'dsa';
    case ManualImport = 'manual_import';
    case PartnerApi = 'partner_api';
    case Phone = 'phone';
    case WalkIn = 'walk_in';
    case Event = 'event';
    case Email = 'email';

    public function getLabel(): string
    {
        return match ($this) {
            self::Website => 'FynnEdge Website',
            self::Facebook => 'Facebook Lead Ads',
            self::Instagram => 'Instagram Lead Ads',
            self::GoogleAds => 'Google Ads',
            self::WhatsApp => 'WhatsApp',
            self::Referral => 'Referral',
            self::Dsa => 'DSA Partners',
            self::ManualImport => 'Manual Import',
            self::PartnerApi => 'Third-party API',
            self::Phone => 'Phone call',
            self::WalkIn => 'Walk-in',
            self::Event => 'Event',
            self::Email => 'Email',
        };
    }

    /**
     * The channels a team member can record a lead from by hand.
     *
     * @return list<self>
     */
    public static function manualEntry(): array
    {
        return [self::Phone, self::WalkIn, self::Referral, self::Event, self::Email, self::WhatsApp];
    }
}

<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Kinds of client accounts in the registry: websites, social profiles,
 * ad accounts and analytics properties.
 */
enum AccountPlatform: string implements HasLabel
{
    case Website = 'website';
    case FacebookPage = 'facebook_page';
    case Instagram = 'instagram';
    case LinkedIn = 'linkedin';
    case YouTube = 'youtube';
    case X = 'x';
    case GoogleBusinessProfile = 'google_business_profile';
    case MetaAds = 'meta_ads';
    case GoogleAds = 'google_ads';
    case LinkedInAds = 'linkedin_ads';
    case GoogleAnalytics = 'google_analytics';
    case SearchConsole = 'search_console';
    case GoogleTagManager = 'google_tag_manager';
    case Other = 'other';

    public function getLabel(): string
    {
        return match ($this) {
            self::FacebookPage => 'Facebook Page',
            self::LinkedIn => 'LinkedIn',
            self::YouTube => 'YouTube',
            self::X => 'X (Twitter)',
            self::GoogleBusinessProfile => 'Google Business Profile',
            self::MetaAds => 'Meta ad account',
            self::GoogleAds => 'Google Ads account',
            self::LinkedInAds => 'LinkedIn ad account',
            self::GoogleAnalytics => 'Google Analytics property',
            self::SearchConsole => 'Search Console property',
            self::GoogleTagManager => 'Google Tag Manager container',
            default => $this->name,
        };
    }

    /**
     * @return 'website'|'social'|'ads'|'analytics'|'other'
     */
    public function category(): string
    {
        return match ($this) {
            self::Website => 'website',
            self::FacebookPage, self::Instagram, self::LinkedIn, self::YouTube, self::X, self::GoogleBusinessProfile => 'social',
            self::MetaAds, self::GoogleAds, self::LinkedInAds => 'ads',
            self::GoogleAnalytics, self::SearchConsole, self::GoogleTagManager => 'analytics',
            self::Other => 'other',
        };
    }
}

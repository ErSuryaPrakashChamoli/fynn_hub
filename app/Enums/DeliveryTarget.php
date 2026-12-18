<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum DeliveryTarget: string implements HasLabel
{
    case Lms = 'lms';
    case Website = 'website';
    case Ga4 = 'ga4';
    case MetaConversions = 'meta_capi';
    case GoogleAdsConversions = 'google_ads';

    public function getLabel(): string
    {
        return match ($this) {
            self::Lms => 'LMS / CRM',
            self::Website => 'Website status push',
            self::Ga4 => 'Google Analytics 4 conversions',
            self::MetaConversions => 'Meta conversions',
            self::GoogleAdsConversions => 'Google Ads conversions',
        };
    }

    public function queue(): string
    {
        return match ($this) {
            self::Lms => 'lms-outbound',
            self::Website => 'website-outbound',
            self::Ga4, self::MetaConversions, self::GoogleAdsConversions => 'conversions-outbound',
        };
    }

    /**
     * The kind of connection this target is reached through, if it is one.
     */
    public function integrationType(): ?IntegrationType
    {
        return match ($this) {
            self::Lms => IntegrationType::Lms,
            self::Website => IntegrationType::Website,
            default => null,
        };
    }

    /**
     * The conversion platform this target reports to, if it is one.
     */
    public function conversionPlatform(): ?ConversionPlatform
    {
        return match ($this) {
            self::Ga4 => ConversionPlatform::Ga4,
            self::MetaConversions => ConversionPlatform::Meta,
            self::GoogleAdsConversions => ConversionPlatform::GoogleAds,
            default => null,
        };
    }
}

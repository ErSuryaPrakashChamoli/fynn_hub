<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Where an ad account's figures come from: imports of the platform's
 * exports, or the platform's API through a connection of the organization.
 */
enum AdDataSource: string implements HasLabel
{
    case Import = 'import';
    case MetaApi = 'meta_api';
    case GoogleAdsApi = 'google_ads_api';
    case LinkedInApi = 'linkedin_api';
    case MicrosoftApi = 'microsoft_api';

    public function getLabel(): string
    {
        return match ($this) {
            self::Import => 'Spreadsheet imports',
            self::MetaApi => 'Meta Marketing API',
            self::GoogleAdsApi => 'Google Ads API',
            self::LinkedInApi => 'LinkedIn Marketing API',
            self::MicrosoftApi => 'Microsoft Advertising API',
        };
    }

    /**
     * The platform whose API this source reads, or null for imports.
     */
    public function platform(): ?AdPlatform
    {
        return match ($this) {
            self::Import => null,
            self::MetaApi => AdPlatform::Meta,
            self::GoogleAdsApi => AdPlatform::Google,
            self::LinkedInApi => AdPlatform::LinkedIn,
            self::MicrosoftApi => AdPlatform::Microsoft,
        };
    }

    public function isApi(): bool
    {
        return $this->platform() !== null;
    }

    /**
     * The sources an account of the platform can use.
     *
     * @return list<self>
     */
    public static function for(?AdPlatform $platform): array
    {
        return array_values(array_filter(self::cases(), fn (self $source): bool => ! $source->isApi() || $source->platform() === $platform));
    }
}

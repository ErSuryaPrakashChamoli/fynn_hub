<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * What a machine client is. The kind decides which endpoints its key opens.
 */
enum ApiClientKind: string implements HasLabel
{
    case Website = 'website';
    case Lms = 'lms';
    case Partner = 'partner';
    case GoogleAds = 'google_ads';

    public function getLabel(): string
    {
        return match ($this) {
            self::Website => 'Website',
            self::Lms => 'LMS / CRM',
            self::Partner => 'Partner / third-party API',
            self::GoogleAds => 'Google Ads lead forms',
        };
    }

    /**
     * @return list<ApiAbility>
     */
    public function abilities(): array
    {
        return match ($this) {
            self::Website => [ApiAbility::WebsiteLeads, ApiAbility::LeadsRead],
            self::Lms => [ApiAbility::LmsEvents, ApiAbility::PoolRead, ApiAbility::PoolClaim],
            self::Partner => [ApiAbility::LeadsCreate, ApiAbility::LeadsRead],
            self::GoogleAds => [ApiAbility::GoogleAdsLeads],
        };
    }

    /**
     * Whether the client signs its requests with an HMAC secret. Google Ads
     * cannot: it proves itself with the key it sends in the lead body.
     */
    public function signsRequests(): bool
    {
        return $this !== self::GoogleAds;
    }

    /**
     * Whether the client must be linked to a lead source.
     */
    public function needsSource(): bool
    {
        return in_array($this, [self::Partner, self::GoogleAds], true);
    }
}

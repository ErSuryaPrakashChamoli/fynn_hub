<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Where a client's lead progress is reported as conversions, so the ad
 * platforms learn which leads became customers. Google Ads conversions go
 * through Google's Data Manager API with a connected Google account.
 */
enum ConversionPlatform: string implements HasLabel
{
    case Ga4 = 'ga4';
    case Meta = 'meta';
    case GoogleAds = 'google_ads';

    public function getLabel(): string
    {
        return match ($this) {
            self::Ga4 => 'Google Analytics 4',
            self::Meta => 'Meta Conversions API',
            self::GoogleAds => 'Google Ads',
        };
    }

    public function target(): DeliveryTarget
    {
        return match ($this) {
            self::Ga4 => DeliveryTarget::Ga4,
            self::Meta => DeliveryTarget::MetaConversions,
            self::GoogleAds => DeliveryTarget::GoogleAdsConversions,
        };
    }

    public function accountLabel(): string
    {
        return match ($this) {
            self::Ga4 => 'Measurement ID',
            self::Meta => 'Dataset (Pixel) ID',
            self::GoogleAds => 'Customer ID',
        };
    }

    /**
     * How long after it happened the platform still takes an event: GA4
     * backdates events by at most 72 hours, Meta takes them for 7 days, and
     * Google Ads takes conversions of clicks up to 90 days old (a stage is
     * reached after the click, so this also keeps stale ones out).
     */
    public function maxEventAgeHours(): int
    {
        return match ($this) {
            self::Ga4 => 72,
            self::Meta => 7 * 24,
            self::GoogleAds => 90 * 24,
        };
    }

    /**
     * The event each stage is sent as unless the client names another:
     * GA4's recommended lead events, and names for Meta's lead stages.
     * Google Ads stages are conversion actions the client creates, so they
     * have no default.
     *
     * @return array<string, string>
     */
    public function defaultStages(): array
    {
        return match ($this) {
            self::Ga4 => [
                ConversionStage::Received->value => 'generate_lead',
                ConversionStage::Qualified->value => 'qualify_lead',
                ConversionStage::Application->value => 'working_lead',
                ConversionStage::Disbursed->value => 'close_convert_lead',
            ],
            self::Meta => [
                ConversionStage::Received->value => 'Lead',
                ConversionStage::Qualified->value => 'QualifiedLead',
                ConversionStage::Application->value => 'SubmitApplication',
                ConversionStage::Approved->value => 'ApprovedLead',
                ConversionStage::Disbursed->value => 'ConvertedLead',
            ],
            self::GoogleAds => [],
        };
    }
}

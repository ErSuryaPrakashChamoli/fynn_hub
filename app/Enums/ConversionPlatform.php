<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Where a client's lead progress is reported as conversions, so the ad
 * platforms learn which leads became customers.
 */
enum ConversionPlatform: string implements HasLabel
{
    case Ga4 = 'ga4';
    case Meta = 'meta';

    public function getLabel(): string
    {
        return match ($this) {
            self::Ga4 => 'Google Analytics 4',
            self::Meta => 'Meta Conversions API',
        };
    }

    public function target(): DeliveryTarget
    {
        return match ($this) {
            self::Ga4 => DeliveryTarget::Ga4,
            self::Meta => DeliveryTarget::MetaConversions,
        };
    }

    public function accountLabel(): string
    {
        return match ($this) {
            self::Ga4 => 'Measurement ID',
            self::Meta => 'Dataset (Pixel) ID',
        };
    }

    /**
     * How long after it happened the platform still takes an event: GA4
     * backdates events by at most 72 hours, Meta takes them for 7 days.
     */
    public function maxEventAgeHours(): int
    {
        return match ($this) {
            self::Ga4 => 72,
            self::Meta => 7 * 24,
        };
    }

    /**
     * The event each stage is sent as unless the client names another:
     * GA4's recommended lead events, and names for Meta's lead stages.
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
        };
    }
}

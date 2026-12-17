<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * What a cross-channel campaign can be made of.
 */
enum MarketingChannelKind: string implements HasLabel
{
    case AdCampaign = 'ad_campaign';
    case AdSet = 'ad_set';
    case Ad = 'ad';
    case Utm = 'utm';
    case MessageCampaign = 'message_campaign';
    case CreatorCampaign = 'creator_campaign';
    case Content = 'content';

    public function getLabel(): string
    {
        return match ($this) {
            self::AdCampaign => 'Ad campaign',
            self::AdSet => 'Ad set',
            self::Ad => 'Ad',
            self::Utm => 'UTM campaign',
            self::MessageCampaign => 'Message campaign',
            self::CreatorCampaign => 'Creator campaign',
            self::Content => 'Content',
        };
    }

    /**
     * Whether it is spend of an ad account, which can have its own budget.
     */
    public function isAd(): bool
    {
        return in_array($this, [self::AdCampaign, self::AdSet, self::Ad], true);
    }

    /**
     * The plan feature it needs.
     */
    public function feature(): Feature
    {
        return match ($this) {
            self::AdCampaign, self::AdSet, self::Ad, self::Utm => Feature::PaidAds,
            self::MessageCampaign => Feature::MarketingAutomation,
            self::CreatorCampaign => Feature::CreatorCampaigns,
            self::Content => Feature::ContentStudio,
        };
    }
}

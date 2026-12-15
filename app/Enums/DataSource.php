<?php

namespace App\Enums;

use Filament\Support\Contracts\HasDescription;
use Filament\Support\Contracts\HasLabel;

/**
 * Where the figures on dashboards and reports come from. Each source has
 * a moment its latest data arrived (DataFreshness), shown as "as of".
 */
enum DataSource: string implements HasDescription, HasLabel
{
    case Leads = 'leads';
    case LmsDeliveries = 'lms_deliveries';
    case LmsProgress = 'lms_progress';
    case AdSpend = 'ad_spend';
    case Website = 'website';
    case MarketingMessages = 'marketing_messages';
    case Distribution = 'distribution';
    case ServiceDelivery = 'service_delivery';
    case SocialPublishing = 'social_publishing';
    case ClientRequests = 'client_requests';

    public function getLabel(): string
    {
        return match ($this) {
            self::Leads => 'Leads',
            self::LmsDeliveries => 'Deliveries to the LMS',
            self::LmsProgress => 'LMS progress',
            self::AdSpend => 'Ad spend',
            self::Website => 'Website analytics',
            self::MarketingMessages => 'Campaign and workflow messages',
            self::Distribution => 'Lead routing',
            self::ServiceDelivery => 'Service delivery',
            self::SocialPublishing => 'Social publishing',
            self::ClientRequests => 'Client requests',
        };
    }

    public function getDescription(): string
    {
        return match ($this) {
            self::Leads => 'Leads received through every intake channel: website, partner API, Meta and Google lead forms, imports and leads added by hand.',
            self::LmsDeliveries => 'FynnHub\'s attempts to send leads to the LMS and the answers the LMS gave.',
            self::LmsProgress => 'Steps and outcomes the LMS reports (by webhook or reconciliation), or that the team records for leads no LMS holds.',
            self::AdSpend => 'Spend, impressions, clicks and platform lead counts, imported from spreadsheets or synced from Meta Ads, by the ad platform\'s day.',
            self::Website => 'Page views, clicks and form events sent by the FynnHub snippet on the organisation\'s websites.',
            self::MarketingMessages => 'Messages campaigns and workflows prepared and sent, and unsubscribes through their links.',
            self::Distribution => 'FynnHub\'s routing decisions (which employee or pool a lead goes to) and the LMS\'s answers.',
            self::ServiceDelivery => 'Deliverables planned from service agreements and their progress.',
            self::SocialPublishing => 'Posts published to social accounts, automatically or confirmed by hand.',
            self::ClientRequests => 'Requests raised by clients or the team on the request desk.',
        };
    }

    /**
     * What the "as of" moment is.
     */
    public function freshnessLabel(): string
    {
        return match ($this) {
            self::Leads => 'Last lead received',
            self::LmsDeliveries => 'Last delivery attempt',
            self::LmsProgress => 'Last LMS update',
            self::AdSpend => 'Last import or sync',
            self::Website => 'Last event received',
            self::MarketingMessages => 'Last message sent',
            self::Distribution => 'Last routing decision',
            self::ServiceDelivery => 'Last deliverable update',
            self::SocialPublishing => 'Last post published',
            self::ClientRequests => 'Last request update',
        };
    }
}

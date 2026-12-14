<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Units of work an agency commits to and delivers.
 */
enum DeliverableKind: string implements HasLabel
{
    case SocialPost = 'social_post';
    case Carousel = 'carousel';
    case Story = 'story';
    case Reel = 'reel';
    case Video = 'video';
    case Graphic = 'graphic';
    case BlogArticle = 'blog_article';
    case Newsletter = 'newsletter';
    case AdCreative = 'ad_creative';
    case AdCampaign = 'ad_campaign';
    case LandingPage = 'landing_page';
    case WebPage = 'web_page';
    case WebsiteUpdate = 'website_update';
    case SeoAudit = 'seo_audit';
    case Backlink = 'backlink';
    case ReviewResponse = 'review_response';
    case AutomationFlow = 'automation_flow';
    case Report = 'report';
    case Meeting = 'meeting';
    case Other = 'other';

    public function getLabel(): string
    {
        return match ($this) {
            self::SocialPost => 'Social media post',
            self::Reel => 'Reel / short video',
            self::Video => 'Long-form video',
            self::Graphic => 'Graphic / creative',
            self::Newsletter => 'Email newsletter',
            self::AdCampaign => 'Ad campaign set-up',
            self::WebPage => 'Website page',
            self::SeoAudit => 'SEO audit',
            self::AutomationFlow => 'Automation workflow',
            self::Report => 'Performance report',
            self::Meeting => 'Strategy meeting',
            default => str($this->name)->headline()->lower()->ucfirst()->toString(),
        };
    }

    /**
     * Whether this kind of work is published somewhere once approved.
     */
    public function isPublishable(): bool
    {
        return in_array($this, [
            self::SocialPost, self::Carousel, self::Story, self::Reel, self::Video, self::BlogArticle,
            self::Newsletter, self::AdCreative, self::AdCampaign, self::LandingPage, self::WebPage,
        ], true);
    }
}

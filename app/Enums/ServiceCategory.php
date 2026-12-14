<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * The kinds of service an agency sells. A catalogue entry belongs to one.
 */
enum ServiceCategory: string implements HasLabel
{
    case SocialMediaManagement = 'social_media_management';
    case ContentMarketing = 'content_marketing';
    case GraphicDesign = 'graphic_design';
    case VideoProduction = 'video_production';
    case PaidAdvertising = 'paid_advertising';
    case Seo = 'seo';
    case WebsiteDevelopment = 'website_development';
    case WebsiteMaintenance = 'website_maintenance';
    case LandingPageDevelopment = 'landing_page_development';
    case LeadGeneration = 'lead_generation';
    case MarketingAutomation = 'marketing_automation';
    case ReputationManagement = 'reputation_management';
    case AnalyticsReporting = 'analytics_reporting';
    case MarketingConsulting = 'marketing_consulting';

    public function getLabel(): string
    {
        return match ($this) {
            self::Seo => 'SEO',
            self::AnalyticsReporting => 'Analytics and reporting',
            default => str($this->name)->headline()->lower()->ucfirst()->toString(),
        };
    }

    /**
     * Suggested monthly deliverables for a new catalogue entry. Quantities
     * are starting points to edit; no prices are suggested.
     *
     * @return list<array{kind: string, quantity: int}>
     */
    public function suggestedCommitments(): array
    {
        $commitments = match ($this) {
            self::SocialMediaManagement => [DeliverableKind::SocialPost->value => 12, DeliverableKind::Reel->value => 4, DeliverableKind::Story->value => 8],
            self::ContentMarketing => [DeliverableKind::BlogArticle->value => 4, DeliverableKind::Newsletter->value => 1],
            self::GraphicDesign => [DeliverableKind::Graphic->value => 20],
            self::VideoProduction => [DeliverableKind::Reel->value => 4, DeliverableKind::Video->value => 1],
            self::PaidAdvertising => [DeliverableKind::AdCampaign->value => 2, DeliverableKind::AdCreative->value => 8, DeliverableKind::Report->value => 1],
            self::Seo => [DeliverableKind::SeoAudit->value => 1, DeliverableKind::BlogArticle->value => 4, DeliverableKind::Backlink->value => 10, DeliverableKind::Report->value => 1],
            self::WebsiteDevelopment => [DeliverableKind::WebPage->value => 5],
            self::WebsiteMaintenance => [DeliverableKind::WebsiteUpdate->value => 4],
            self::LandingPageDevelopment => [DeliverableKind::LandingPage->value => 1],
            self::LeadGeneration => [DeliverableKind::AdCampaign->value => 1, DeliverableKind::LandingPage->value => 1, DeliverableKind::Report->value => 1],
            self::MarketingAutomation => [DeliverableKind::AutomationFlow->value => 2],
            self::ReputationManagement => [DeliverableKind::ReviewResponse->value => 30, DeliverableKind::Report->value => 1],
            self::AnalyticsReporting => [DeliverableKind::Report->value => 2],
            self::MarketingConsulting => [DeliverableKind::Meeting->value => 2, DeliverableKind::Report->value => 1],
        };

        return array_map(fn (string $kind, int $quantity): array => ['kind' => $kind, 'quantity' => $quantity], array_keys($commitments), $commitments);
    }
}

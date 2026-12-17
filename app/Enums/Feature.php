<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Product capabilities a plan can include. Checked through
 * App\Services\Platform\Entitlements, never by comparing plan names.
 */
enum Feature: string implements HasLabel
{
    case LeadIntake = 'lead_intake';
    case MetaLeadAds = 'meta_lead_ads';
    case LmsIntegration = 'lms_integration';
    case WebsiteStatusPush = 'website_status_push';
    case ClientWorkspaces = 'client_workspaces';
    case ClientPortal = 'client_portal';
    case ReportExports = 'report_exports';
    case PartnerApi = 'partner_api';
    case AgencyCrm = 'agency_crm';
    case ServiceDelivery = 'service_delivery';
    case ContentStudio = 'content_studio';
    case SocialPublishing = 'social_publishing';
    case PaidAds = 'paid_ads';
    case Seo = 'seo';
    case WebsiteAnalytics = 'website_analytics';
    case MarketingAutomation = 'marketing_automation';
    case Finance = 'finance';
    case CreatorCampaigns = 'creator_campaigns';
    case Reputation = 'reputation';
    case AiDrafting = 'ai_drafting';
    case CustomRoles = 'custom_roles';

    public function getLabel(): string
    {
        return match ($this) {
            self::LeadIntake => 'Lead intake',
            self::MetaLeadAds => 'Meta Lead Ads',
            self::LmsIntegration => 'LMS / CRM integration',
            self::WebsiteStatusPush => 'Website status push',
            self::ClientWorkspaces => 'Multiple workspaces',
            self::ClientPortal => 'Client portal users',
            self::ReportExports => 'Report exports',
            self::PartnerApi => 'Partner API',
            self::AgencyCrm => 'Agency CRM (prospects pipeline)',
            self::ServiceDelivery => 'Services and delivery tracking',
            self::ContentStudio => 'Content studio and asset library',
            self::SocialPublishing => 'Social publishing',
            self::PaidAds => 'Ad spend and cost per lead',
            self::Seo => 'SEO projects, rankings and audits',
            self::WebsiteAnalytics => 'Website analytics, funnels and A/B tests',
            self::MarketingAutomation => 'Campaigns, templates and audiences',
            self::Finance => 'Invoices, payments and finance',
            self::CreatorCampaigns => 'Creator (influencer) campaigns',
            self::Reputation => 'Reviews and mentions',
            self::AiDrafting => 'AI drafting (approved by a member)',
            self::CustomRoles => 'Custom roles',
        };
    }
}

<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Subscription plans: the features each includes and its limits (null means
 * unlimited). Prices and billing live with the payment provider once one is
 * chosen; FLI only enforces what a plan allows.
 */
enum Plan: string implements HasLabel
{
    case Trial = 'trial';
    case Business = 'business';
    case Agency = 'agency';
    case Enterprise = 'enterprise';

    public function getLabel(): string
    {
        return ucfirst($this->value);
    }

    /**
     * @return list<Feature>
     */
    public function features(): array
    {
        return match ($this) {
            self::Trial => [Feature::LeadIntake, Feature::MetaLeadAds, Feature::PartnerApi],
            self::Business => [Feature::LeadIntake, Feature::MetaLeadAds, Feature::PartnerApi, Feature::LmsIntegration, Feature::WebsiteStatusPush, Feature::ClientWorkspaces, Feature::ReportExports, Feature::PaidAds, Feature::Seo, Feature::WebsiteAnalytics, Feature::MarketingAutomation, Feature::CreatorCampaigns, Feature::Reputation, Feature::AiDrafting, Feature::CustomRoles],
            self::Agency, self::Enterprise => Feature::cases(),
        };
    }

    public function includes(Feature $feature): bool
    {
        return in_array($feature, $this->features(), true);
    }

    /**
     * @return array{seats: ?int, workspaces: ?int, leads_per_month: ?int, ai_drafts_per_month: ?int}
     */
    public function limits(): array
    {
        return match ($this) {
            self::Trial => ['seats' => 3, 'workspaces' => 1, 'leads_per_month' => 500, 'ai_drafts_per_month' => 0],
            self::Business => ['seats' => 15, 'workspaces' => 5, 'leads_per_month' => 20_000, 'ai_drafts_per_month' => 300],
            self::Agency => ['seats' => 50, 'workspaces' => 100, 'leads_per_month' => 100_000, 'ai_drafts_per_month' => 2_000],
            self::Enterprise => ['seats' => null, 'workspaces' => null, 'leads_per_month' => null, 'ai_drafts_per_month' => null],
        };
    }

    /**
     * Plans are listed from the smallest to the largest.
     */
    public function isSmallerThan(self $other): bool
    {
        return array_search($this, self::cases(), true) < array_search($other, self::cases(), true);
    }

    /**
     * @param  'seats'|'workspaces'|'leads_per_month'|'ai_drafts_per_month'  $limit
     */
    public function limit(string $limit): ?int
    {
        return $this->limits()[$limit];
    }
}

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

    public function getLabel(): string
    {
        return match ($this) {
            self::Leads => 'Leads',
            self::LmsDeliveries => 'Deliveries to the LMS',
            self::LmsProgress => 'LMS progress',
            self::AdSpend => 'Ad spend',
            self::Website => 'Website analytics',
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
        };
    }
}

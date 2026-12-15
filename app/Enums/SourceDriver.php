<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * How a source's payloads are read. Adding a source with an existing driver
 * needs configuration only; a new payload format needs a new driver.
 */
enum SourceDriver: string implements HasLabel
{
    case WebsiteFynnOnV1 = 'website_fynnon_v1';
    case MetaLeadAds = 'meta_lead_ads';
    case PartnerApiV1 = 'partner_api_v1';
    case CsvImport = 'csv_import';
    case GoogleAdsLeadForms = 'google_ads_lead_forms';
    case ManualEntry = 'manual_entry';

    public function getLabel(): string
    {
        return match ($this) {
            self::WebsiteFynnOnV1 => 'FynnEdge website (FynnOn module, schema v1)',
            self::MetaLeadAds => 'Meta Lead Ads (webhook and Graph API)',
            self::PartnerApiV1 => 'Partner API (FynnHub canonical format v1)',
            self::CsvImport => 'CSV import',
            self::GoogleAdsLeadForms => 'Google Ads lead forms (webhook)',
            self::ManualEntry => 'Entered by the team (phone, walk-in, events)',
        };
    }
}

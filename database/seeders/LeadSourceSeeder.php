<?php

namespace Database\Seeders;

use App\Enums\LeadChannel;
use App\Enums\SourceDriver;
use App\Models\LeadSource;
use Illuminate\Database\Seeder;

/**
 * The ten initial lead sources. Existing rows are left as an administrator
 * configured them; only missing sources are created.
 */
class LeadSourceSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        foreach ($this->sources() as $code => $source) {
            LeadSource::query()->firstOrCreate(['code' => $code], $source);
        }
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function sources(): array
    {
        return [
            LeadSource::Website => [
                'name' => 'FynnEdge Website',
                'channel' => LeadChannel::Website,
                'driver' => SourceDriver::WebsiteFynnOnV1,
                'is_active' => true,
                'distribute_to_lms' => true,
                'settings' => [
                    // Website form types (the FynnOn payload's `source`) sent on to the LMS.
                    // OTP-only verifications are recorded but not distributed (decision D4).
                    'distributable_form_types' => ['enquiry', 'credit_score_check', 'online_application', 'loan_application'],
                ],
                'description' => 'Enquiries and applications pushed by the website\'s FynnOn module (schema v1).',
            ],
            LeadSource::Facebook => [
                'name' => 'Facebook Lead Ads',
                'channel' => LeadChannel::Facebook,
                'driver' => SourceDriver::MetaLeadAds,
                'is_active' => true,
                'distribute_to_lms' => true,
                'description' => 'Instant Form leads from Facebook, received by webhook and fetched from the Graph API.',
            ],
            LeadSource::Instagram => [
                'name' => 'Instagram Lead Ads',
                'channel' => LeadChannel::Instagram,
                'driver' => SourceDriver::MetaLeadAds,
                'is_active' => true,
                'distribute_to_lms' => true,
                'description' => 'Instant Form leads from Instagram ads (Meta reports platform "ig").',
            ],
            'google_ads' => [
                'name' => 'Google Ads',
                'channel' => LeadChannel::GoogleAds,
                'driver' => SourceDriver::GoogleAdsLeadForms,
                'is_active' => false,
                'distribute_to_lms' => true,
                'description' => 'Google Ads lead forms, received by webhook. Issue a Google Ads API client linked to this source and paste its URL and key into each form.',
            ],
            'whatsapp' => [
                'name' => 'WhatsApp',
                'channel' => LeadChannel::WhatsApp,
                'driver' => SourceDriver::PartnerApiV1,
                'is_active' => false,
                'distribute_to_lms' => true,
                'description' => 'Reserved for a WhatsApp Business provider posting through the partner API.',
            ],
            'referral' => [
                'name' => 'Referral',
                'channel' => LeadChannel::Referral,
                'driver' => SourceDriver::PartnerApiV1,
                'is_active' => false,
                'distribute_to_lms' => true,
                'description' => 'Customer and employee referrals.',
            ],
            'dsa' => [
                'name' => 'DSA Partners',
                'channel' => LeadChannel::Dsa,
                'driver' => SourceDriver::PartnerApiV1,
                'is_active' => false,
                'distribute_to_lms' => true,
                'description' => 'Direct Selling Agents posting leads through the partner API.',
            ],
            LeadSource::ManualImport => [
                'name' => 'Manual Import',
                'channel' => LeadChannel::ManualImport,
                'driver' => SourceDriver::CsvImport,
                'is_active' => true,
                'distribute_to_lms' => true,
                'description' => 'CSV files uploaded by Operations users.',
            ],
            LeadSource::Direct => [
                'name' => 'Phone, walk-in and events',
                'channel' => LeadChannel::Phone,
                'driver' => SourceDriver::ManualEntry,
                'is_active' => true,
                'distribute_to_lms' => true,
                'description' => 'Leads the team enters by hand from calls, visits, referrals and events (Leads → Add lead).',
            ],
            LeadSource::PartnerApi => [
                'name' => 'Third-party APIs',
                'channel' => LeadChannel::PartnerApi,
                'driver' => SourceDriver::PartnerApiV1,
                'is_active' => false,
                'distribute_to_lms' => true,
                'description' => 'Other systems posting leads in FynnHub\'s canonical format.',
            ],
        ];
    }
}

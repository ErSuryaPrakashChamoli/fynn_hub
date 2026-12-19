<?php

namespace Database\Seeders\Demo;

use App\Enums\AdDataSource;
use App\Enums\AdPlatform;
use App\Enums\ImportStatus;
use App\Models\AdAccount;
use App\Models\AdSpendImport;
use App\Models\AdSpendSnapshot;
use App\Support\Tenancy\TenantContext;

/**
 * Marketing → Ad accounts: two months of daily spend, as imported from the
 * ad platforms' own exports. The campaigns are those the leads name.
 */
class AdvertisingSeeder extends DemoModuleSeeder
{
    public const int Days = 60;

    /**
     * Platform => [account, external ID, campaigns: ID => [name, daily spend, clicks per ₹100, leads a day]].
     *
     * @var array<string, array{string, string, array<string, array{string, int, float, float}>}>
     */
    public const array Accounts = [
        'meta' => ['Sunrise Meta ads', 'act_1000000001', [
            '120210000001' => ['Home loans – lead form', 1800, 4.2, 1.1],
            '120210000002' => ['Festive home loans', 1200, 5.1, 0.6],
        ]],
        'google' => ['Sunrise Google Ads', '100-000-0001', [
            '22000000001' => ['home-loan-search', 2200, 2.6, 0.9],
        ]],
    ];

    public function guide(): array
    {
        return [
            'Marketing → Ad accounts, Spend imports' => 'A Meta and a Google account with 60 days of spend',
            'Marketing → Cost per lead' => 'Spend beside the leads each campaign really brought, and cost per qualified lead',
        ];
    }

    public function run(): void
    {
        mt_srand(60);

        $client = $this->client(self::LendingClient);
        $by = $this->member('marketing');

        foreach (self::Accounts as $platform => [$name, $externalId, $campaigns]) {
            $account = AdAccount::query()->create([
                'workspace_id' => $client->getKey(),
                'platform' => AdPlatform::from($platform),
                'name' => $name,
                'external_id' => $externalId,
                'currency' => 'INR',
                'source' => AdDataSource::Import,
                'is_active' => true,
                'created_by_user_id' => $by->getKey(),
            ]);

            $import = AdSpendImport::query()->create([
                'workspace_id' => $client->getKey(),
                'ad_account_id' => $account->getKey(),
                'user_id' => $by->getKey(),
                'file_name' => $platform.'-ads-export.csv',
                'file_path' => '',
                'file_hash' => hash('sha256', 'demo '.$platform),
                'file_size' => 18000,
                'format' => 'csv',
                'headers' => ['Day', 'Campaign ID', 'Campaign', 'Cost', 'Impressions', 'Clicks', 'Leads'],
                'column_map' => ['date' => 'Day', 'campaign_id' => 'Campaign ID', 'campaign_name' => 'Campaign', 'spend' => 'Cost', 'impressions' => 'Impressions', 'clicks' => 'Clicks', 'leads' => 'Leads'],
                'status' => ImportStatus::Completed,
                'total_rows' => count($campaigns) * self::Days,
                'imported_rows' => count($campaigns) * self::Days,
                'failed_rows' => 0,
                'date_from' => $this->date(self::Days),
                'date_until' => $this->date(1),
                'completed_at' => now(),
            ]);

            $rows = [];

            foreach ($campaigns as $id => [$campaign, $daily, $clicksPerHundred, $leads]) {
                for ($daysAgo = self::Days; $daysAgo >= 1; $daysAgo--) {
                    $spend = round($daily * mt_rand(80, 120) / 100, 2);
                    $clicks = (int) round($spend / 100 * $clicksPerHundred * mt_rand(85, 115) / 100);
                    $rows[] = [
                        'organization_id' => TenantContext::id(),
                        'workspace_id' => $client->getKey(),
                        'ad_account_id' => $account->getKey(),
                        'date' => $this->date($daysAgo),
                        'campaign_key' => (string) $id,
                        'campaign_id' => (string) $id,
                        'campaign_name' => $campaign,
                        'spend' => $spend,
                        'impressions' => $clicks * mt_rand(45, 70),
                        'clicks' => $clicks,
                        'reported_leads' => mt_rand(1, 100) <= ($leads - floor($leads)) * 100 ? (int) ceil($leads) : (int) floor($leads),
                        'currency' => 'INR',
                        'source' => AdDataSource::Import->value,
                        'ad_spend_import_id' => $import->getKey(),
                        'fetched_at' => now(),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];
                }
            }

            AdSpendSnapshot::query()->insert($rows);
        }
    }
}

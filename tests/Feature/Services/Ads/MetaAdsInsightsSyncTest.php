<?php

use App\Enums\AdDataSource;
use App\Enums\AlertStatus;
use App\Enums\Plan;
use App\Models\AdAccount;
use App\Models\AdSpendSnapshot;
use App\Models\Alert;
use App\Models\MetaConnection;
use App\Models\Organization;
use App\Services\Ads\MetaAdsInsightsSync;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    config(['fynnhub.meta.app_id' => '1234', 'fynnhub.meta.app_secret' => 'meta-app-secret']);
    $this->connection = MetaConnection::factory()->create();
    $this->account = AdAccount::factory()->create(['external_id' => '1234567890', 'source' => AdDataSource::MetaApi, 'meta_connection_id' => $this->connection->id]);
    $this->sync = app(MetaAdsInsightsSync::class);
    $this->since = CarbonImmutable::parse('2026-12-01');
    $this->until = CarbonImmutable::parse('2026-12-02');
});

function insightsRow(string $day, string $spend, array $actions = [], string $adId = '130001'): array
{
    return ['campaign_id' => '120001', 'campaign_name' => 'Home loan leads', 'adset_id' => '125001', 'adset_name' => 'Salaried 25-45', 'ad_id' => $adId, 'ad_name' => "Ad {$adId}", 'date_start' => $day, 'spend' => $spend, 'impressions' => '20000', 'clicks' => '400', 'actions' => $actions, 'account_currency' => 'INR'];
}

it('reads every page of daily figures per ad and stores them', function () {
    Http::fake(['graph.facebook.com/*' => Http::sequence()
        ->push(['data' => [insightsRow('2026-12-01', '1200.50', [['action_type' => 'lead', 'value' => '12'], ['action_type' => 'link_click', 'value' => '400']]), insightsRow('2026-12-01', '300', adId: '130002')], 'paging' => ['cursors' => ['after' => 'NEXT'], 'next' => 'https://graph.facebook.com/next']])
        ->push(['data' => [insightsRow('2026-12-02', '800', [['action_type' => 'onsite_conversion.lead_grouped', 'value' => '7']])], 'paging' => ['cursors' => ['after' => 'END']]])]);

    expect($this->sync->sync($this->account, $this->since, $this->until))->toBe(2);

    expect(AdSpendSnapshot::query()->orderBy('date')->orderBy('ad_key')->get()->map(fn (AdSpendSnapshot $snapshot): array => [$snapshot->date->toDateString(), $snapshot->campaign_key, $snapshot->adset_key, $snapshot->ad_key, $snapshot->ad_name, $snapshot->spend, $snapshot->reported_leads, $snapshot->source])->all())
        ->toBe([
            ['2026-12-01', '120001', '125001', '130001', 'Ad 130001', '1200.50', 12, AdDataSource::MetaApi],
            ['2026-12-01', '120001', '125001', '130002', 'Ad 130002', '300.00', 0, AdDataSource::MetaApi],
            ['2026-12-02', '120001', '125001', '130001', 'Ad 130001', '800.00', 7, AdDataSource::MetaApi],
        ]);
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/act_1234567890/insights') && $request->data()['level'] === 'ad' && str_contains($request->data()['fields'], 'adset_id,adset_name,ad_id,ad_name') && ($request->data()['after'] ?? null) === null);
    Http::assertSent(fn (Request $request): bool => ($request->data()['after'] ?? null) === 'NEXT');
    expect($this->account->fresh())->last_synced_at->not->toBeNull()->last_sync_error->toBeNull();
});

it('keeps what was stored and raises an alert when Meta refuses, then resolves it', function () {
    AdSpendSnapshot::factory()->create(['ad_account_id' => $this->account->id, 'date' => '2026-12-01', 'campaign_id' => '120001', 'spend' => 500, 'source' => AdDataSource::MetaApi]);
    $failing = true;
    Http::fake(['graph.facebook.com/*' => function () use (&$failing) {
        return $failing
            ? Http::response(['error' => ['code' => 200, 'message' => 'Requires ads_read permission']], 403)
            : Http::response(['data' => [insightsRow('2026-12-01', '650')]]);
    }]);

    expect($this->sync->sync($this->account, $this->since, $this->until))->toBeNull()
        ->and(AdSpendSnapshot::query()->sole()->spend)->toBe('500.00')
        ->and($this->account->fresh()->last_sync_error)->toContain('ads_read')
        ->and(Alert::query()->where('key', MetaAdsInsightsSync::alertKey($this->account))->sole()->status)->toBe(AlertStatus::Open);

    $failing = false;

    expect($this->sync->sync($this->account, $this->since, $this->until))->toBe(1)
        ->and(AdSpendSnapshot::query()->sole()->spend)->toBe('650.00')
        ->and(Alert::query()->where('key', MetaAdsInsightsSync::alertKey($this->account))->sole()->status)->toBe(AlertStatus::Resolved);
});

it('keeps what was stored when Meta has more pages than one sync reads', function () {
    AdSpendSnapshot::factory()->create(['ad_account_id' => $this->account->id, 'date' => '2026-12-01', 'campaign_id' => '120001', 'spend' => 500, 'source' => AdDataSource::MetaApi]);
    Http::fake(['graph.facebook.com/*' => Http::response(['data' => [insightsRow('2026-12-01', '1')], 'paging' => ['cursors' => ['after' => 'MORE'], 'next' => 'https://graph.facebook.com/next']])]);

    expect($this->sync->sync($this->account, $this->since, $this->until))->toBeNull()
        ->and($this->account->fresh()->last_sync_error)->toContain('Read fewer days')
        ->and(AdSpendSnapshot::query()->sole()->spend)->toBe('500.00');
    Http::assertSentCount(MetaAdsInsightsSync::MaxPages);
});

it('refuses figures in another currency than the account\'s', function () {
    Http::fake(['graph.facebook.com/*' => Http::response(['data' => [[...insightsRow('2026-12-01', '10'), 'account_currency' => 'USD']]])]);

    expect($this->sync->sync($this->account, $this->since, $this->until))->toBeNull()
        ->and($this->account->fresh()->last_sync_error)->toContain('USD')
        ->and(AdSpendSnapshot::query()->count())->toBe(0);
});

it('does not call Meta for an account without a token', function () {
    Http::fake();
    $this->account->update(['meta_connection_id' => null]);

    expect($this->sync->sync($this->account->fresh(), $this->since, $this->until))->toBeNull();
    Http::assertNothingSent();
});

it('reads spend from the command for organizations whose plan includes ad spend', function () {
    Http::fake(['graph.facebook.com/*' => Http::response(['data' => [insightsRow(today()->toDateString(), '99')]])]);
    $trial = Organization::factory()->plan(Plan::Trial)->create();
    TenantContext::run($trial, fn () => AdAccount::factory()->create(['source' => AdDataSource::MetaApi, 'meta_connection_id' => MetaConnection::factory()->create()->id]));

    $this->artisan('fynnhub:ads-sync', ['--days' => 2])->assertSuccessful();

    expect(AdSpendSnapshot::query()->sole()->ad_account_id)->toBe($this->account->id);
    Http::assertSentCount(1);
});

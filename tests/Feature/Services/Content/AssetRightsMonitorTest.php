<?php

use App\Enums\AlertStatus;
use App\Enums\Plan;
use App\Models\Alert;
use App\Models\Asset;
use App\Models\Organization;
use App\Services\Content\AssetRightsMonitor;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-14 10:00'));
});

it('warns once about rights expiring soon or expired, and clears the warning when renewed', function () {
    $expiring = Asset::factory()->create(['title' => 'Stock skyline', 'rights_expire_on' => '2026-12-20']);
    Asset::factory()->create(['title' => 'Creator reel', 'rights_expire_on' => '2026-12-01']);
    Asset::factory()->create(['rights_expire_on' => '2027-06-30']);
    Asset::factory()->create(['rights_expire_on' => '2026-12-18', 'archived_at' => now()]);

    expect(app(AssetRightsMonitor::class)->run())->toBe(['expiring' => 1, 'expired' => 1]);
    app(AssetRightsMonitor::class)->run();

    $alert = Alert::query()->where('key', AssetRightsMonitor::AlertKey)->sole();
    expect($alert->title)->toContain('1 expiring within 14 days, 1 expired')
        ->and($alert->message)->toContain('Stock skyline (20 Dec 2026)');

    $expiring->update(['rights_expire_on' => '2027-12-31']);
    Asset::query()->where('title', 'Creator reel')->update(['archived_at' => now()]);
    app(AssetRightsMonitor::class)->run();

    expect($alert->fresh()->status)->toBe(AlertStatus::Resolved);
});

it('checks only organizations whose plan includes the content studio', function () {
    $business = Organization::factory()->plan(Plan::Business)->create();
    TenantContext::run($business, fn () => Asset::factory()->create(['rights_expire_on' => '2026-12-15']));
    Asset::factory()->create(['rights_expire_on' => '2026-12-15']);

    $this->artisan('fynnhub:asset-rights')->assertSuccessful();

    expect(Alert::query()->withoutGlobalScopes()->where('key', AssetRightsMonitor::AlertKey)->pluck('organization_id')->all())->toBe([$this->organization->id]);
});

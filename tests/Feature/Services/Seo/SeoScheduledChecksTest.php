<?php

use App\Enums\Plan;
use App\Enums\SeoAuditFrequency;
use App\Enums\SeoAuditStatus;
use App\Enums\SeoSpeedCheckStatus;
use App\Jobs\RunSeoAudit;
use App\Jobs\RunSeoSpeedCheck;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\SeoAudit;
use App\Models\SeoProject;
use App\Models\SeoSpeedCheck;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Queue;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-14 22:00:00'));
    Queue::fake();
    config(['fynnhub.seo.pagespeed_key' => 'test-pagespeed-key', 'fynnhub.seo.speed_check_every_days' => 7]);
});

/**
 * A project whose last audit started some days ago, or that was never
 * audited.
 */
function seoProjectAudited(SeoAuditFrequency $frequency, ?int $daysAgo, array $attributes = [], SeoAuditStatus $status = SeoAuditStatus::Completed): SeoProject
{
    $project = SeoProject::factory()->create(['audit_frequency' => $frequency, ...$attributes]);

    if ($daysAgo !== null) {
        $audit = SeoAudit::query()->create(['seo_project_id' => $project->id, 'status' => $status, 'max_pages' => 10]);
        $audit->forceFill(['created_at' => now()->subDays($daysAgo)])->save();
    }

    return $project;
}

it('starts the audits that are due on their schedule, and only those', function () {
    $weeklyDue = seoProjectAudited(SeoAuditFrequency::Weekly, 7);
    $weeklyRecent = seoProjectAudited(SeoAuditFrequency::Weekly, 6);
    $monthlyDue = seoProjectAudited(SeoAuditFrequency::Monthly, null);
    $monthlyRecent = seoProjectAudited(SeoAuditFrequency::Monthly, 20);
    $manual = seoProjectAudited(SeoAuditFrequency::Manual, 90);
    $inactive = seoProjectAudited(SeoAuditFrequency::Weekly, 30, ['is_active' => false]);
    $stillRunning = seoProjectAudited(SeoAuditFrequency::Weekly, 9, status: SeoAuditStatus::Running);
    config(['fynnhub.seo.pagespeed_key' => null]);

    $this->artisan('fynnhub:seo-checks')->assertSuccessful();

    $queued = SeoAudit::query()->where('status', SeoAuditStatus::Queued)->get();

    expect($queued->pluck('seo_project_id')->all())->toEqualCanonicalizing([$weeklyDue->id, $monthlyDue->id])
        ->and($queued->pluck('requested_by_user_id')->unique()->all())->toBe([null])
        ->and(AuditLog::query()->where('action', 'seo_audit.requested')->pluck('description')->all())
        ->toEqualCanonicalizing(["Site audit of {$monthlyDue->domain} started on schedule", "Site audit of {$weeklyDue->domain} started on schedule"]);
    Queue::assertPushed(RunSeoAudit::class, 2);
    expect(SeoAudit::query()->whereIn('seo_project_id', [$weeklyRecent->id, $monthlyRecent->id, $manual->id, $inactive->id, $stillRunning->id])->where('status', SeoAuditStatus::Queued)->exists())->toBeFalse();
});

it('checks the speed of active sites due a check, only when a PageSpeed key is set', function () {
    $due = SeoProject::factory()->create();
    $checkedRecently = SeoProject::factory()->create();
    SeoSpeedCheck::factory()->create(['seo_project_id' => $checkedRecently->id, 'created_at' => now()->subDays(2)]);
    SeoProject::factory()->create(['is_active' => false]);

    config(['fynnhub.seo.pagespeed_key' => null]);
    $this->artisan('fynnhub:seo-checks')->assertSuccessful();

    expect(SeoSpeedCheck::query()->where('status', SeoSpeedCheckStatus::Queued)->exists())->toBeFalse();

    config(['fynnhub.seo.pagespeed_key' => 'test-pagespeed-key']);
    $this->artisan('fynnhub:seo-checks')->assertSuccessful();

    $queued = SeoSpeedCheck::query()->where('status', SeoSpeedCheckStatus::Queued)->get();

    expect($queued->pluck('seo_project_id')->unique()->values()->all())->toBe([$due->id])
        ->and($queued->pluck('strategy')->map->value->sort()->values()->all())->toBe(['desktop', 'mobile'])
        ->and($queued->pluck('requested_by_user_id')->unique()->all())->toBe([null]);
    Queue::assertPushed(RunSeoSpeedCheck::class, 2);
});

it('checks only organizations whose plan includes SEO', function () {
    $trial = Organization::factory()->plan(Plan::Trial)->create();
    TenantContext::run($trial, fn () => seoProjectAudited(SeoAuditFrequency::Weekly, null));
    $ours = seoProjectAudited(SeoAuditFrequency::Weekly, null);

    $this->artisan('fynnhub:seo-checks')->assertSuccessful();

    expect(SeoAudit::query()->withoutGlobalScopes()->pluck('organization_id')->all())->toBe([$this->organization->id])
        ->and(SeoSpeedCheck::query()->withoutGlobalScopes()->pluck('seo_project_id')->unique()->all())->toBe([$ours->id]);
});

<?php

use App\Enums\AgreementStatus;
use App\Enums\DeliverableKind;
use App\Enums\DeliverableStatus;
use App\Enums\Plan;
use App\Enums\ReportingFrequency;
use App\Models\Deliverable;
use App\Models\Organization;
use App\Models\ServiceAgreement;
use App\Services\Delivery\DeliveryPlanner;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-14 10:00'));
    $this->planner = app(DeliveryPlanner::class);
});

it('plans each commitment for the month, due at month end', function () {
    $agreement = ServiceAgreement::factory()->create();

    $created = $this->planner->planMonth($agreement, now());

    expect($created)->toBe(4);
    $deliverables = Deliverable::query()->orderBy('id')->get();
    expect($deliverables->where('kind', DeliverableKind::SocialPost))->toHaveCount(3)
        ->and($deliverables->where('kind', DeliverableKind::Report))->toHaveCount(1)
        ->and($deliverables->first())
        ->status->toBe(DeliverableStatus::Planned)
        ->workspace_id->toBe($agreement->workspace_id)
        ->title->toBe('Social media post 1 of 3 — Dec 2026')
        ->due_on->toDateString()->toBe('2026-12-31');
});

it('only tops up a planned month and leaves cancellations cancelled', function () {
    $agreement = ServiceAgreement::factory()->create();
    $this->planner->planMonth($agreement, now());
    Deliverable::query()->where('kind', DeliverableKind::SocialPost)->first()->update(['status' => DeliverableStatus::Cancelled]);

    expect($this->planner->planMonth($agreement, now()))->toBe(0);

    $agreement->update(['commitments' => [['kind' => 'social_post', 'quantity' => 5], ['kind' => 'report', 'quantity' => 1]]]);

    expect($this->planner->planMonth($agreement, now()))->toBe(2)
        ->and(Deliverable::query()->count())->toBe(6);
});

it('plans nothing for an agreement that is not active in the month', function (array $attributes) {
    $agreement = ServiceAgreement::factory()->create($attributes);

    expect($this->planner->planMonth($agreement, now()))->toBe(0)
        ->and(Deliverable::query()->count())->toBe(0);
})->with([
    'paused' => [['status' => AgreementStatus::Paused]],
    'draft' => [['status' => AgreementStatus::Draft]],
    'starts next month' => [['starts_on' => '2027-01-01']],
    'ended last month' => [['starts_on' => '2026-01-01', 'ends_on' => '2026-11-30']],
]);

it('makes work due on the last day of an agreement that ends mid-month', function () {
    $agreement = ServiceAgreement::factory()->create(['ends_on' => '2026-12-20']);

    $this->planner->planMonth($agreement, now());

    expect(Deliverable::query()->pluck('due_on')->map->toDateString()->unique()->all())->toBe(['2026-12-20']);
});

it('plans every organization with service delivery from the command', function () {
    ServiceAgreement::factory()->create();
    $business = Organization::factory()->plan(Plan::Business)->create();
    TenantContext::run($business, fn () => ServiceAgreement::factory()->create());

    $this->artisan('fynnhub:plan-deliverables', ['--month' => '2026-12'])->assertSuccessful();
    $this->artisan('fynnhub:plan-deliverables')->assertSuccessful();

    expect(Deliverable::query()->count())->toBe(4)
        ->and(TenantContext::run($business, fn () => Deliverable::query()->count()))->toBe(0);
});

it('refuses a month that is not YYYY-MM', function () {
    $this->artisan('fynnhub:plan-deliverables', ['--month' => '12-2026'])->assertExitCode(2);
});

it('plans client reports at the agreed reporting frequency when the commitments do not count them', function (ReportingFrequency $frequency, string $month, ?string $endsOn, array $dueDates) {
    $agreement = ServiceAgreement::factory()->create([
        'commitments' => [['kind' => DeliverableKind::SocialPost->value, 'quantity' => 1]],
        'reporting_frequency' => $frequency,
        'starts_on' => '2026-10-01',
        'ends_on' => $endsOn,
    ]);

    $this->planner->planMonth($agreement, CarbonImmutable::parse($month));
    $this->planner->planMonth($agreement, CarbonImmutable::parse($month));

    expect(Deliverable::query()->where('kind', DeliverableKind::Report)->orderBy('due_on')->get()->map(fn (Deliverable $report): string => $report->due_on->toDateString())->all())->toBe($dueDates);
})->with([
    'weekly, on Fridays' => [ReportingFrequency::Weekly, '2026-12-01', null, ['2026-12-04', '2026-12-11', '2026-12-18', '2026-12-25']],
    'weekly, until the agreement ends' => [ReportingFrequency::Weekly, '2026-12-01', '2026-12-20', ['2026-12-04', '2026-12-11', '2026-12-18']],
    'fortnightly' => [ReportingFrequency::Fortnightly, '2026-12-01', null, ['2026-12-15', '2026-12-31']],
    'monthly' => [ReportingFrequency::Monthly, '2026-12-01', null, ['2026-12-31']],
    'quarterly, in the quarter\'s last month' => [ReportingFrequency::Quarterly, '2026-12-01', null, ['2026-12-31']],
    'quarterly, within the quarter' => [ReportingFrequency::Quarterly, '2026-11-01', null, []],
]);

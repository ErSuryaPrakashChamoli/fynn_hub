<?php

use App\Enums\AttributionDimension;
use App\Enums\AttributionModel;
use App\Enums\LmsMilestone;
use App\Models\Lead;
use App\Models\LeadLmsState;
use App\Models\LeadSource;
use App\Models\LeadSubmission;
use App\Services\Reports\AttributionReport;
use App\Services\Reports\ReportFilters;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

/**
 * A touchpoint: a submission of the lead, with its campaign.
 */
function touchpoint(Lead $lead, LeadSource $source, ?string $campaign, string $receivedAt): void
{
    $submission = LeadSubmission::query()->create([
        'lead_id' => $lead->id,
        'lead_source_id' => $source->id,
        'external_id' => fake()->uuid(),
        'received_at' => $receivedAt,
    ]);

    if ($campaign !== null) {
        $submission->attribution()->create(['lead_id' => $lead->id, 'utm_source' => 'google', 'utm_medium' => 'cpc', 'utm_campaign' => $campaign]);
    }
}

function attributionFilters(): ReportFilters
{
    return ReportFilters::fromArray(['startDate' => now()->subDays(7)->toDateString(), 'endDate' => now()->toDateString()]);
}

it('credits campaigns by model and adds up to the number of leads', function () {
    $this->freezeSecond();
    $website = LeadSource::factory()->create(['name' => 'Website']);
    $disbursed = Lead::factory()->for($website, 'source')->create(['lms_milestone' => LmsMilestone::Disbursed]);
    LeadLmsState::query()->create(['lead_id' => $disbursed->id, 'disbursed_amount' => 300000]);
    touchpoint($disbursed, $website, 'brand', now()->subDays(3)->toDateTimeString());
    touchpoint($disbursed, $website, null, now()->subDays(2)->toDateTimeString());
    touchpoint($disbursed, $website, 'retargeting', now()->subDay()->toDateTimeString());
    $single = Lead::factory()->for($website, 'source')->create();
    touchpoint($single, $website, 'brand', now()->toDateTimeString());

    $report = app(AttributionReport::class);
    $credit = fn (AttributionModel $model): array => $report->rows(attributionFilters(), $model, AttributionDimension::Campaign)
        ->mapWithKeys(fn (array $row): array => [$row['group'] => [$row['leads'], $row['disbursed'], $row['disbursed_amount']]])
        ->all();

    expect($credit(AttributionModel::FirstTouch))->toBe(['brand' => [2.0, 1.0, 300000.0]])
        ->and($credit(AttributionModel::LastTouch))->toBe(['brand' => [1.0, 0.0, 0.0], 'retargeting' => [1.0, 1.0, 300000.0]])
        ->and($credit(AttributionModel::Linear))->toEqual(['brand' => [1.33, 0.33, 100000.0], '(no campaign)' => [0.33, 0.33, 100000.0], 'retargeting' => [0.33, 0.33, 100000.0]])
        ->and($credit(AttributionModel::PositionBased))->toBe(['brand' => [1.4, 0.4, 120000.0], 'retargeting' => [0.4, 0.4, 120000.0], '(no campaign)' => [0.2, 0.2, 60000.0]]);

    expect(collect(AttributionModel::cases())->map(fn (AttributionModel $model): float => round($report->rows(attributionFilters(), $model, AttributionDimension::Source)->sum('leads'), 2))->unique()->all())
        ->toBe([2.0]);
});

it('groups touchpoints by the source that sent each one', function () {
    $website = LeadSource::factory()->create(['name' => 'Website']);
    $partner = LeadSource::factory()->create(['name' => 'DSA partner']);
    $lead = Lead::factory()->for($website, 'source')->create();
    touchpoint($lead, $website, null, now()->subDay()->toDateTimeString());
    touchpoint($lead, $partner, null, now()->toDateTimeString());

    expect(app(AttributionReport::class)->rows(attributionFilters(), AttributionModel::LastTouch, AttributionDimension::Source)->pluck('leads', 'group')->all())
        ->toBe(['DSA partner' => 1.0]);
});

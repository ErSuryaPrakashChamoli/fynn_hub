<?php

use App\Enums\LmsMilestone;
use App\Enums\LmsOutcome;
use App\Enums\ReviewStatus;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Services\Reports\LeadQualityReport;
use App\Services\Reports\ReportFilters;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

it('reports each source\'s outcome and rejection rates and average score', function () {
    $partner = LeadSource::factory()->create(['name' => 'DSA partner']);
    Lead::factory()->for($partner, 'source')->create(['quality_score' => 80, 'lms_milestone' => LmsMilestone::Disbursed]);
    Lead::factory()->for($partner, 'source')->create(['quality_score' => 60, 'lms_milestone' => LmsMilestone::Qualified]);
    Lead::factory()->for($partner, 'source')->create(['quality_score' => 20, 'review_status' => ReviewStatus::Rejected]);
    Lead::factory()->for($partner, 'source')->create(['quality_score' => 40, 'lms_outcome' => LmsOutcome::NotInterested]);

    $row = app(LeadQualityReport::class)->bySource(ReportFilters::fromArray([]))->sole();

    expect($row)->toMatchArray([
        'group' => 'DSA partner',
        'leads' => 4,
        'average_score' => 50.0,
        'rejected_rate' => 25.0,
        'qualified_rate' => 50.0,
        'approved_rate' => 25.0,
        'disbursed_rate' => 25.0,
        'lost_rate' => 25.0,
    ]);
});

it('compares outcomes across score bands, best band first', function () {
    Lead::factory()->create(['quality_score' => 90, 'lms_milestone' => LmsMilestone::Approved]);
    Lead::factory()->create(['quality_score' => 75]);
    Lead::factory()->create(['quality_score' => 10]);
    Lead::factory()->create(['quality_score' => null]);

    expect(app(LeadQualityReport::class)->byScoreBand(ReportFilters::fromArray([]))->map(fn (array $row): array => [$row['group'], $row['leads'], $row['approved_rate']])->all())
        ->toBe([
            ['High (70–100)', 2, 50.0],
            ['Low (0–39)', 1, 0.0],
            ['Not scored', 1, 0.0],
        ]);
});

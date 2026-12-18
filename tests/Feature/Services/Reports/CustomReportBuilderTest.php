<?php

use App\Enums\DistributionStatus;
use App\Enums\LeadChannel;
use App\Enums\LmsMilestone;
use App\Enums\LmsOutcome;
use App\Enums\ReportDimension;
use App\Enums\ReportFormat;
use App\Enums\ReportMetric;
use App\Enums\ReportType;
use App\Enums\ReviewStatus;
use App\Models\CustomReport;
use App\Models\Lead;
use App\Models\LeadLmsState;
use App\Models\LeadSource;
use App\Models\LmsEmployee;
use App\Models\LoanProduct;
use App\Models\Organization;
use App\Models\Workspace;
use App\Services\Reports\CustomReportBuilder;
use App\Services\Reports\LeadReport;
use App\Services\Reports\ReportFilters;
use App\Services\Reports\ReportTables;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-14 12:00', 'Asia/Kolkata'));
});

/**
 * A lead received now (unless the attributes say otherwise), with the
 * LMS's state of it when one is given.
 *
 * @param  array<string, mixed>  $lead
 * @param  array<string, mixed>|null  $state
 */
function customReportLead(array $lead = [], ?array $state = null): Lead
{
    $created = Lead::factory()->create($lead);

    if ($state !== null) {
        LeadLmsState::query()->create(['lead_id' => $created->id, ...$state]);
    }

    return $created;
}

/**
 * The report run as its page runs it: its own filters over the dates.
 *
 * @param  array<string, mixed>  $report
 * @return array{columns: list<string>, rows: list<list<string|int|float|null>>, totals: list<string|int|float|null>}
 */
function runCustomReport(array $report, ?string $startDate = null, ?string $endDate = null): array
{
    $custom = CustomReport::factory()->make($report);

    return app(CustomReportBuilder::class)->run($custom, $custom->reportFilters($startDate, $endDate));
}

it('adds up every metric for each source, the largest first and names breaking ties', function () {
    $website = LeadSource::factory()->create(['name' => 'Website']);
    $google = LeadSource::factory()->create(['name' => 'google ads']);
    $meta = LeadSource::factory()->create(['name' => 'Meta ads']);
    customReportLead(['lead_source_id' => $meta->id, 'lms_milestone' => LmsMilestone::Approved, 'lms_outcome' => LmsOutcome::NotEligible, 'quality_score' => 50], ['approved_amount' => 200000]);
    customReportLead(['lead_source_id' => $meta->id, 'lms_outcome' => LmsOutcome::Dropped]);
    customReportLead(['lead_source_id' => $website->id, 'distribution_status' => DistributionStatus::Delivered, 'lms_milestone' => LmsMilestone::Disbursed, 'quality_score' => 80], ['approved_amount' => 500000, 'disbursed_amount' => 400000]);
    customReportLead(['lead_source_id' => $website->id, 'distribution_status' => DistributionStatus::Delivered, 'lms_milestone' => LmsMilestone::Qualified, 'quality_score' => 60], ['approved_amount' => 300000, 'disbursed_amount' => 100]);
    customReportLead(['lead_source_id' => $website->id, 'review_status' => ReviewStatus::Rejected, 'lms_outcome' => LmsOutcome::NotInterested]);
    customReportLead(['lead_source_id' => $google->id, 'lms_milestone' => LmsMilestone::InProcess]);
    customReportLead(['lead_source_id' => $google->id, 'lms_milestone' => LmsMilestone::Contacted]);
    customReportLead(['lead_source_id' => $website->id, 'received_at' => now()->subDays(40)]);

    $report = runCustomReport(['metrics' => array_column(ReportMetric::cases(), 'value')]);

    expect($report['columns'])->toBe(['Source', 'Leads', 'Accepted by LMS', 'Rejected in review', 'Qualified or later', 'Approved or later', 'Disbursed', 'Not interested / not eligible', 'Amount approved', 'Amount disbursed', 'Average quality score', 'Qualified rate %', 'Disbursal rate %'])
        ->and($report['rows'])->toBe([
            ['Website', 3, 2, 1, 2, 1, 1, 1, 500000.0, 400000.0, 70.0, 66.7, 33.3],
            ['google ads', 2, 0, 0, 1, 0, 0, 0, 0.0, 0.0, null, 50.0, 0.0],
            ['Meta ads', 2, 0, 0, 1, 1, 0, 1, 200000.0, 0.0, 50.0, 50.0, 0.0],
        ])
        ->and($report['totals'])->toBe(['Total', 7, 2, 1, 4, 2, 1, 2, 700000.0, 400000.0, 63.3, 57.1, 14.3]);
});

it('groups by employee and then platform, ordering each by the first metric and naming employees as the LMS does', function () {
    LmsEmployee::query()->create(['lms_employee_id' => 'E1', 'name' => 'Ravi Kumar']);
    LmsEmployee::query()->create(['lms_employee_id' => 'E2', 'name' => 'Asha Rao']);
    LmsEmployee::query()->create(['lms_employee_id' => '101', 'name' => 'Kiran Das']);
    $disbursed = fn (string $channel, ?string $employee, float $amount, ?string $name = null): Lead => customReportLead(
        ['channel' => $channel, 'lms_milestone' => $amount > 0 ? LmsMilestone::Disbursed : null],
        ['assignee_lms_id' => $employee, 'assignee_name' => $name, 'disbursed_amount' => $amount],
    );
    $disbursed('facebook', 'E1', 50000);
    $disbursed('website', 'E1', 100000);
    $disbursed('facebook', 'E2', 120000);
    $disbursed('website', 'E3', 0, 'Meera Nair');
    $disbursed('website', '101', 0, 'Old name');
    $disbursed('website', null, 999999);
    customReportLead(['channel' => 'website', 'quality_score' => 40]);

    $report = runCustomReport(['dimension' => ReportDimension::Employee, 'second_dimension' => ReportDimension::Platform, 'metrics' => ['average_quality_score', 'disbursed_amount']]);
    [$facebook, $website] = [LeadChannel::Facebook->getLabel(), LeadChannel::Website->getLabel()];

    expect($report['columns'])->toBe(['Employee (LMS)', 'Platform', 'Amount disbursed', 'Average quality score'])
        ->and($report['rows'])->toBe([
            ['Ravi Kumar', $website, 100000.0, null],
            ['Ravi Kumar', $facebook, 50000.0, null],
            ['Asha Rao', $facebook, 120000.0, null],
            ['Kiran Das', $website, 0.0, null],
            ['Meera Nair', $website, 0.0, null],
            ['Not with an employee', $website, 999999.0, 40.0],
        ])
        ->and($report['totals'])->toBe(['Total', '', 1269999.0, 40.0]);
});

it('groups by the LMS team whatever its case, with this organization\'s employees only and a blank team as none', function () {
    LmsEmployee::query()->create(['lms_employee_id' => 'E1', 'name' => 'One', 'team' => 'North']);
    LmsEmployee::query()->create(['lms_employee_id' => 'E2', 'name' => 'Two', 'team' => 'north']);
    LmsEmployee::query()->create(['lms_employee_id' => 'E3', 'name' => 'Three', 'team' => 'South']);
    LmsEmployee::query()->create(['lms_employee_id' => 'E4', 'name' => 'Four']);
    LmsEmployee::query()->create(['lms_employee_id' => 'E6', 'name' => 'Six', 'team' => '']);
    TenantContext::run(Organization::factory()->create(), function (): void {
        LmsEmployee::query()->create(['lms_employee_id' => 'E1', 'name' => 'Elsewhere', 'team' => 'West']);
        LmsEmployee::query()->create(['lms_employee_id' => 'E5', 'name' => 'Elsewhere too', 'team' => 'North']);
    });

    foreach (['E1', 'E2', 'E3', 'E4', 'E5', 'E6', null] as $employee) {
        customReportLead(state: ['assignee_lms_id' => $employee]);
    }

    customReportLead();

    expect(runCustomReport(['dimension' => ReportDimension::Team, 'metrics' => ['leads']])['rows'])->toBe([
        ['North', 2],
        ['South', 1],
        ['No team', 5],
    ]);
});

it('groups by the local day, week from Monday or month a lead arrived, in order, across a daylight-saving change', function () {
    $this->organization->update(['timezone' => 'Europe/London']);
    $this->travelTo(CarbonImmutable::parse('2026-04-02 12:00', 'Europe/London'));

    foreach (['2026-03-25 12:00', '2026-03-28 23:30', '2026-03-29 00:30', '2026-03-29 23:30', '2026-03-31 10:00', '2026-04-01 09:00', '2026-04-01 10:00'] as $utc) {
        customReportLead(['received_at' => CarbonImmutable::parse($utc, 'UTC')]);
    }

    $rows = fn (ReportDimension $dimension): array => runCustomReport(['dimension' => $dimension, 'metrics' => ['leads']], '2026-03-26', '2026-04-01')['rows'];

    expect($rows(ReportDimension::Day))->toBe([['28 Mar 2026', 1], ['29 Mar 2026', 1], ['30 Mar 2026', 1], ['31 Mar 2026', 1], ['01 Apr 2026', 2]])
        ->and($rows(ReportDimension::Week))->toBe([['Week of 23 Mar 2026', 2], ['Week of 30 Mar 2026', 4]])
        ->and($rows(ReportDimension::Month))->toBe([['Mar 2026', 4], ['Apr 2026', 2]]);
});

it('counts only the leads the member may see, narrowed by the report\'s filters, with client and product names', function () {
    $acme = Workspace::factory()->create(['name' => 'Acme Homes']);
    $other = Workspace::factory()->create(['name' => 'Other Client']);
    $homeLoan = LoanProduct::factory()->create(['name' => 'Home loan']);
    customReportLead(['workspace_id' => $acme->id, 'channel' => 'facebook', 'loan_product_id' => $homeLoan->id]);
    customReportLead(['workspace_id' => $acme->id, 'channel' => 'facebook']);
    customReportLead(['workspace_id' => $acme->id, 'channel' => 'website', 'loan_product_id' => $homeLoan->id]);
    customReportLead(['workspace_id' => $other->id, 'channel' => 'facebook', 'loan_product_id' => $homeLoan->id]);
    $narrowed = fn (ReportDimension $dimension): array => runCustomReport(['dimension' => $dimension, 'metrics' => ['leads'], 'filters' => ['channel' => 'facebook']])['rows'];

    expect($narrowed(ReportDimension::Client))->toBe([['Acme Homes', 2], ['Other Client', 1]])
        ->and($narrowed(ReportDimension::Product))->toBe([['Home loan', 2], ['Not specified', 1]]);

    TenantContext::restrictToWorkspaces([$acme->id]);

    expect($narrowed(ReportDimension::Client))->toBe([['Acme Homes', 2]])
        ->and(runCustomReport(['dimension' => ReportDimension::Client, 'metrics' => ['leads']])['rows'])->toBe([['Acme Homes', 3]]);
});

it('gives totals with no rows when no lead is in the range', function () {
    expect(runCustomReport(['dimension' => ReportDimension::Source, 'second_dimension' => ReportDimension::Day, 'metrics' => ['leads', 'qualified_rate']]))->toBe([
        'columns' => ['Source', 'Day received', 'Leads', 'Qualified rate %'],
        'rows' => [],
        'totals' => ['Total', '', 0, null],
    ]);
});

it('writes a custom report under its own name, and needs the report to write one', function () {
    customReportLead(['channel' => 'facebook']);
    $tables = app(ReportTables::class);
    $filters = ReportFilters::fromArray(['startDate' => '2026-12-01', 'endDate' => '2026-12-14']);
    $report = CustomReport::factory()->make(['name' => 'Platforms — December', 'dimension' => ReportDimension::Platform, 'metrics' => ['leads']]);

    expect($tables->table(ReportType::Custom, $filters, custom: $report))->toBe([['Platform', 'Leads'], [[LeadChannel::Facebook->getLabel(), 1], ['Total', 1]]])
        ->and($tables->filename(ReportType::Custom, $filters, ReportFormat::Csv, $report))->toBe('fynnhub-platforms-december-2026-12-01-to-2026-12-14.csv')
        ->and($tables->filename(ReportType::Custom, $filters, ReportFormat::Excel, $report->fill(['name' => '!!!'])))->toBe('fynnhub-custom-report-2026-12-01-to-2026-12-14.xlsx')
        ->and(fn () => $tables->table(ReportType::Custom, $filters))->toThrow(InvalidArgumentException::class);
});

it('keeps employees and teams of two LMSs with the same employee id apart', function () {
    $client = Workspace::factory()->create();
    LmsEmployee::query()->create(['lms_employee_id' => '7', 'name' => 'Ravi Kumar', 'team' => 'North']);
    LmsEmployee::query()->create(['lms_scope' => $client->id, 'lms_employee_id' => '7', 'name' => 'Priya Sharma', 'team' => 'South']);
    customReportLead(state: ['assignee_lms_id' => '7']);
    customReportLead(state: ['assignee_lms_id' => '7']);
    customReportLead(['lms_scope' => $client->id], ['assignee_lms_id' => '7']);
    customReportLead(state: ['assignee_lms_id' => '8', 'assignee_name' => 'Amit of the agency']);
    customReportLead(['lms_scope' => $client->id], ['assignee_lms_id' => '8', 'assignee_name' => 'Zara of the client']);
    customReportLead(state: ['assignee_lms_id' => '9']);
    TenantContext::run(Organization::factory()->create(), fn () => LmsEmployee::query()->create(['lms_employee_id' => '9', 'name' => 'Nina', 'team' => 'North']));
    $rows = fn (ReportDimension $dimension): array => runCustomReport(['dimension' => $dimension, 'metrics' => ['leads']])['rows'];

    expect($rows(ReportDimension::Employee))->toBe([['Ravi Kumar', 2], ['9', 1], ['Amit of the agency', 1], ['Priya Sharma', 1], ['Zara of the client', 1]])
        ->and($rows(ReportDimension::Team))->toBe([['North', 2], ['South', 1], ['No team', 3]])
        ->and(app(LeadReport::class)->totals(ReportFilters::fromArray(['team' => 'North']))['received'])->toBe(2)
        ->and(app(LeadReport::class)->totals(ReportFilters::fromArray(['team' => 'South']))['received'])->toBe(1);
});

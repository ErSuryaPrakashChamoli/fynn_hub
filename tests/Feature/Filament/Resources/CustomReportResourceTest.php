<?php

use App\Enums\LeadChannel;
use App\Enums\LmsMilestone;
use App\Enums\ReportDimension;
use App\Enums\ReportMetric;
use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Filament\Resources\CustomReports\CustomReportResource;
use App\Filament\Resources\CustomReports\Pages\CreateCustomReport;
use App\Filament\Resources\CustomReports\Pages\EditCustomReport;
use App\Filament\Resources\CustomReports\Pages\ListCustomReports;
use App\Filament\Resources\CustomReports\Pages\ViewCustomReport;
use App\Models\AuditLog;
use App\Models\CustomReport;
use App\Models\Lead;
use App\Models\LeadLmsState;
use App\Models\LeadSource;
use App\Models\LmsEmployee;
use App\Models\LoanProduct;
use App\Models\MarketingCampaign;
use App\Models\ReportSchedule;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-14 12:00', 'Asia/Kolkata'));
    $this->analyst = User::factory()->role(UserRole::Analyst)->create();
});

/**
 * Leads by platform: two Facebook leads in the last 30 days (one
 * disbursed, scored 80), one Facebook lead from October and one website
 * lead the report's filter leaves out.
 */
function platformReport(): CustomReport
{
    $disbursed = Lead::factory()->create(['channel' => LeadChannel::Facebook, 'lms_milestone' => LmsMilestone::Disbursed, 'quality_score' => 80]);
    LeadLmsState::query()->create(['lead_id' => $disbursed->id, 'disbursed_amount' => 400000]);
    Lead::factory()->create(['channel' => LeadChannel::Facebook]);
    Lead::factory()->create(['channel' => LeadChannel::Facebook, 'received_at' => CarbonImmutable::parse('2026-10-05 12:00', 'Asia/Kolkata')->utc()]);
    Lead::factory()->create(['channel' => LeadChannel::Website]);

    return CustomReport::factory()->create([
        'name' => 'By platform',
        'dimension' => ReportDimension::Platform,
        'metrics' => ['leads', 'disbursed_amount', 'average_quality_score', 'disbursal_rate'],
        'filters' => ['channel' => 'facebook'],
    ]);
}

it('builds a report from the dimensions, metrics and filters it offers', function () {
    LmsEmployee::query()->create(['lms_employee_id' => 'E1', 'name' => 'Ravi Kumar', 'team' => 'North']);

    Livewire::actingAs($this->analyst)
        ->test(CreateCustomReport::class)
        ->fillForm([
            'name' => '  Monthly by team ',
            'dimension' => ReportDimension::Month->value,
            'second_dimension' => ReportDimension::Team->value,
            'metrics' => [ReportMetric::DisbursalRate->value, ReportMetric::Leads->value],
            'filters' => ['channel' => LeadChannel::Facebook->value, 'team' => 'North'],
        ])
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertRedirect(CustomReportResource::getUrl('view', ['record' => CustomReport::query()->sole()]));

    expect(CustomReport::query()->sole())
        ->name->toBe('Monthly by team')
        ->dimension->toBe(ReportDimension::Month)
        ->second_dimension->toBe(ReportDimension::Team)
        ->metrics->toBe(['leads', 'disbursal_rate'])
        ->filters->toBe(['channel' => 'facebook', 'team' => 'North'])
        ->created_by_user_id->toBe($this->analyst->id);
});

it('refuses a name already taken, a second dimension that repeats the first or a second time, and metrics it does not offer', function () {
    CustomReport::factory()->create(['name' => 'Taken']);
    $create = fn (array $data) => Livewire::actingAs($this->analyst)
        ->test(CreateCustomReport::class)
        ->fillForm(['name' => 'New', 'dimension' => ReportDimension::Month->value, 'metrics' => [ReportMetric::Leads->value], ...$data])
        ->call('create');

    $create(['name' => ' Taken '])->assertHasFormErrors(['name']);
    $create(['second_dimension' => ReportDimension::Month->value])->assertHasFormErrors(['second_dimension']);
    $create(['second_dimension' => ReportDimension::Week->value])->assertHasFormErrors(['second_dimension']);
    $create(['metrics' => []])->assertHasFormErrors(['metrics']);
    $create(['metrics' => ['cost_per_lead']])->assertHasFormErrors(['metrics']);
    $create(['dimension' => ReportDimension::Day->value, 'second_dimension' => ReportDimension::Source->value])->assertHasNoFormErrors();

    expect(CustomReport::query()->orderBy('name')->pluck('name')->all())->toBe(['New', 'Taken']);
});

it('changes a report, keeping its own name and refusing another\'s', function () {
    $report = CustomReport::factory()->create(['name' => 'Mine']);
    CustomReport::factory()->create(['name' => 'Theirs']);

    Livewire::actingAs($this->analyst)
        ->test(EditCustomReport::class, ['record' => $report->getRouteKey()])
        ->fillForm(['name' => 'Theirs'])
        ->call('save')
        ->assertHasFormErrors(['name']);

    Livewire::actingAs($this->analyst)
        ->test(EditCustomReport::class, ['record' => $report->getRouteKey()])
        ->fillForm(['dimension' => ReportDimension::Platform->value, 'second_dimension' => ReportDimension::Platform->value, 'metrics' => [ReportMetric::Lost->value, ReportMetric::Leads->value], 'filters' => ['channel' => LeadChannel::Website->value]])
        ->call('save')
        ->assertHasFormErrors(['second_dimension'])
        ->fillForm(['second_dimension' => null])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertRedirect(CustomReportResource::getUrl('view', ['record' => $report]));

    expect($report->fresh())->name->toBe('Mine')->dimension->toBe(ReportDimension::Platform)->metrics->toBe(['leads', 'lost'])->filters->toBe(['channel' => 'website']);
});

it('shows the report for the last 30 days or the dates chosen, which stay in the address', function () {
    $report = platformReport();

    Livewire::actingAs($this->analyst)
        ->test(ViewCustomReport::class, ['record' => $report->getRouteKey()])
        ->assertSee('15 Nov 2026 – 14 Dec 2026')
        ->assertSee('Platform: '.LeadChannel::Facebook->getLabel())
        ->assertSeeInOrder(['Platform', 'Leads', 'Amount disbursed', 'Average quality score', 'Disbursal rate %', LeadChannel::Facebook->getLabel(), '2', 'INR 400,000.00', '80.0', '50.0%', 'Total', '2', 'INR 400,000.00', '80.0', '50.0%'])
        ->assertDontSee(LeadChannel::Website->getLabel())
        ->callAction('dates', data: ['startDate' => '2026-10-01', 'endDate' => '2026-12-14'])
        ->assertSet('startDate', '2026-10-01')
        ->assertSee('01 Oct 2026 – 14 Dec 2026')
        ->assertSeeInOrder([LeadChannel::Facebook->getLabel(), '3', 'INR 400,000.00', '80.0', '33.3%']);

    Livewire::withQueryParams(['startDate' => '2026-12-14', 'endDate' => '2026-12-14'])
        ->actingAs($this->analyst)
        ->test(ViewCustomReport::class, ['record' => $report->getRouteKey()])
        ->assertSee('14 Dec 2026')
        ->assertDontSee('– 14 Dec 2026')
        ->assertSeeInOrder([LeadChannel::Facebook->getLabel(), '2']);

    Livewire::actingAs($this->analyst)
        ->test(ViewCustomReport::class, ['record' => $report->getRouteKey()])
        ->callAction('dates', data: ['startDate' => '2026-01-01', 'endDate' => '2026-01-31'])
        ->assertSee('No leads in these dates.');
});

it('shows amounts, scores, rates and counts as they read, and nothing as a dash', function () {
    $page = Livewire::actingAs($this->analyst)->test(ViewCustomReport::class, ['record' => CustomReport::factory()->create()->getRouteKey()])->instance();

    expect($page->display(ReportMetric::ApprovedAmount, 1234567.5))->toBe('INR 1,234,567.50')
        ->and($page->display(ReportMetric::AverageQualityScore, 71.25))->toBe('71.3')
        ->and($page->display(ReportMetric::QualifiedRate, 12.5))->toBe('12.5%')
        ->and($page->display(ReportMetric::Leads, 12345))->toBe('12,345')
        ->and($page->display(ReportMetric::DisbursalRate, null))->toBe('—');
});

it('describes the leads a report is narrowed to, without naming what the member cannot see', function () {
    $acme = Workspace::factory()->create(['name' => 'Acme Homes']);
    $report = CustomReport::factory()->create(['filters' => [
        'sourceId' => LeadSource::factory()->create(['name' => 'Website form'])->id,
        'productId' => LoanProduct::factory()->create(['name' => 'Home loan'])->id,
        'workspaceId' => $acme->id,
        'campaignId' => MarketingCampaign::factory()->create(['workspace_id' => $acme->id, 'name' => 'Diwali'])->id,
        'channel' => 'website',
        'team' => 'North',
    ]]);
    $label = TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace';

    expect(CustomReportResource::describeFilters($report))->toBe('Source: Website form · Loan product: Home loan · '.$label.': Acme Homes · Campaign: Diwali · Platform: '.LeadChannel::Website->getLabel().' · Team: North')
        ->and(CustomReportResource::describeFilters(CustomReport::factory()->create()))->toBe('All leads');

    TenantContext::restrictToWorkspaces([Workspace::factory()->create()->id]);

    expect(CustomReportResource::describeFilters($report))->toBe('Source: Website form · Loan product: Home loan · '.$label.': not available · Campaign: not available · Platform: '.LeadChannel::Website->getLabel().' · Team: North');
});

it('exports every row and the totals for the dates shown, and records the export', function () {
    $report = platformReport();

    $component = Livewire::actingAs($this->analyst)
        ->test(ViewCustomReport::class, ['record' => $report->getRouteKey()])
        ->callAction('export', data: ['format' => 'csv'])
        ->assertFileDownloaded('fynnhub-by-platform-2026-11-15-to-2026-12-14.csv');

    expect(array_map(str_getcsv(...), explode("\n", trim(ltrim(downloadedCsv($component), "\xEF\xBB\xBF")))))->toBe([
        ['Platform', 'Leads', 'Amount disbursed', 'Average quality score', 'Disbursal rate %'],
        [LeadChannel::Facebook->getLabel(), '2', '400000', '80', '50'],
        ['Total', '2', '400000', '80', '50'],
    ])
        ->and(AuditLog::query()->where('action', 'report.exported')->sole())
        ->description->toBe('Exported custom report "By platform" as CSV')
        ->properties->toMatchArray(['report' => 'custom', 'custom_report_id' => $report->id, 'format' => 'csv', 'filters' => [...$report->reportFilters()->toArray()]]);
});

it('shows the first 1,000 rows and says how many there are', function () {
    $template = Lead::factory()->create()->getAttributes();
    unset($template['id']);

    foreach (array_chunk(range(1, 1000), 200) as $days) {
        DB::table('leads')->insert(array_map(fn (int $day): array => [
            ...$template,
            'reference' => 'FH-DAY-'.$day,
            'central_lead_id' => (string) Str::ulid(),
            'received_at' => now()->subDays($day)->utc()->toDateTimeString(),
        ], $days));
    }

    $report = CustomReport::factory()->create(['dimension' => ReportDimension::Day, 'metrics' => ['leads']]);

    Livewire::withQueryParams(['startDate' => '2023-01-01', 'endDate' => '2026-12-14'])
        ->actingAs($this->analyst)
        ->test(ViewCustomReport::class, ['record' => $report->getRouteKey()])
        ->assertSee('Only the first 1,000 of 1,001 rows are shown.')
        ->assertSeeInOrder(['19 Mar 2024', '13 Dec 2026', 'Total', '1,001'])
        ->assertDontSeeHtml('<td class="py-2 pe-3">14 Dec 2026</td>');
});

it('is open to staff who see reports, built by those who may export them, and closed to client users', function () {
    $report = CustomReport::factory()->create();
    $scheduled = CustomReport::factory()->create();
    ReportSchedule::factory()->create(['report' => 'custom', 'custom_report_id' => $scheduled->id]);

    $this->actingAs(User::factory()->role(UserRole::IntegrationAdmin)->create());
    $this->get(CustomReportResource::getUrl('index'))->assertOk();
    $this->get(CustomReportResource::getUrl('view', ['record' => $report]))->assertOk();
    $this->get(CustomReportResource::getUrl('create'))->assertForbidden();
    $this->get(CustomReportResource::getUrl('edit', ['record' => $report]))->assertForbidden();

    Livewire::test(ViewCustomReport::class, ['record' => $report->getRouteKey()])
        ->assertActionHidden('export')
        ->assertActionHidden('edit')
        ->assertActionVisible('dates');

    $client = User::factory()->role(UserRole::Client, $this->organization, WorkspaceAccess::Selected)->create();
    $this->actingAs($client);
    $this->get(CustomReportResource::getUrl('index'))->assertForbidden();
    $this->get(CustomReportResource::getUrl('view', ['record' => $report]))->assertForbidden();

    Livewire::actingAs($this->analyst)
        ->test(ListCustomReports::class)
        ->assertActionHidden(TestAction::make('delete')->table($scheduled))
        ->callAction(TestAction::make('delete')->table($report));

    expect(CustomReport::query()->pluck('id')->all())->toBe([$scheduled->id]);
});

<?php

use App\Enums\DistributionStatus;
use App\Enums\LmsMilestone;
use App\Enums\UserRole;
use App\Filament\Pages\Reports;
use App\Models\AuditLog;
use App\Models\Contact;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\User;
use App\Services\Reports\LeadReport;
use App\Services\Reports\ReportFilters;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

function downloadedCsv(Testable $component): string
{
    return base64_decode((string) data_get($component->effects, 'download.content'));
}

it('counts each stage once per lead received in the range', function () {
    $this->freezeTime();
    $website = LeadSource::factory()->website()->create();
    $other = LeadSource::factory()->create();

    Lead::factory()->for($website, 'source')->create(['distribution_status' => DistributionStatus::Delivered, 'lms_milestone' => LmsMilestone::Disbursed]);
    Lead::factory()->for($website, 'source')->create(['distribution_status' => DistributionStatus::Delivered, 'lms_milestone' => LmsMilestone::Assigned, 'submissions_count' => 3]);
    Lead::factory()->for($website, 'source')->create(['distribution_status' => DistributionStatus::NotDistributable]);
    Lead::factory()->for($other, 'source')->create(['distribution_status' => DistributionStatus::RejectedByLms]);
    Lead::factory()->for($website, 'source')->create(['received_at' => now()->subDays(40)]);

    $report = app(LeadReport::class);
    $filters = ReportFilters::fromArray(['startDate' => now()->subDays(29)->toDateString(), 'endDate' => now()->toDateString()]);
    $totals = $report->totals($filters);
    $websiteRow = $report->bySource($filters)->firstWhere('group', $website->id);

    expect($totals)->toMatchArray([
        'received' => 4,
        'repeated' => 1,
        'delivered' => 2,
        'not_distributable' => 1,
        'rejected' => 1,
        'assigned' => 2,
        'approved' => 1,
        'disbursed' => 1,
    ])
        ->and($websiteRow['received'])->toBe(3)
        ->and($report->totals(ReportFilters::fromArray(['sourceId' => $other->id]))['received'])->toBe(1);
});

it('fills every day of the range in the daily series', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-04 12:00'));
    Lead::factory()->create(['received_at' => now()->subDay()]);

    $daily = app(LeadReport::class)->daily(ReportFilters::fromArray(['startDate' => '2026-12-01', 'endDate' => '2026-12-04']));

    expect($daily)->toBe(['2026-12-01' => 0, '2026-12-02' => 0, '2026-12-03' => 1, '2026-12-04' => 0]);
});

it('exports a lead list with masked contacts, neutralised formulas and an audit entry', function () {
    $user = User::factory()->role(UserRole::Analyst)->create();
    $this->actingAs($user);
    Lead::factory()->for(Contact::factory()->withMobile('9876543210'))->create(['customer_name' => '=HYPERLINK("http://evil.test")']);

    $component = Livewire::test(Reports::class)
        ->callAction('export', data: ['report' => 'leads', 'include_contact' => true])
        ->assertFileDownloaded();

    $csv = downloadedCsv($component);

    expect($csv)->toContain('******3210')
        ->not->toContain('9876543210')
        ->toContain("'=HYPERLINK")
        ->and(AuditLog::query()->where('action', 'report.exported')->sole()->properties)
        ->toMatchArray(['report' => 'leads', 'include_contact' => false]);
});

it('includes full contact details only when a permitted user asks for them', function () {
    $this->actingAs(User::factory()->role(UserRole::Operations)->create());
    Lead::factory()->for(Contact::factory()->withMobile('9876543210'))->create();

    $component = Livewire::test(Reports::class)
        ->callAction('export', data: ['report' => 'leads', 'include_contact' => true]);

    expect(downloadedCsv($component))->toContain('9876543210')
        ->and(AuditLog::query()->where('action', 'report.exported')->sole()->properties['include_contact'])->toBeTrue();
});

it('exports the summary by source', function () {
    $this->actingAs(User::factory()->role(UserRole::Operations)->create());
    $website = LeadSource::factory()->website()->create();
    Lead::factory()->count(2)->for($website, 'source')->create();

    $component = Livewire::test(Reports::class)
        ->callAction('export', data: ['report' => 'by_source']);

    $lines = array_map('str_getcsv', explode("\n", trim(ltrim(downloadedCsv($component), "\xEF\xBB\xBF"))));

    expect($lines[0][0])->toBe('Source')
        ->and($lines[1][0])->toBe('FynnEdge Website')
        ->and($lines[1][1])->toBe('2');
});

it('hides the export from roles without the export permission', function () {
    $this->actingAs(User::factory()->role(UserRole::Auditor)->create());

    Livewire::test(Reports::class)->assertActionHidden('export');
});

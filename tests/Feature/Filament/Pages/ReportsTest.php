<?php

use App\Enums\DistributionStatus;
use App\Enums\LmsMilestone;
use App\Enums\ReportFormat;
use App\Enums\ReportType;
use App\Enums\UserRole;
use App\Filament\Pages\Reports;
use App\Models\AuditLog;
use App\Models\Contact;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Distribution\LeadDistributor;
use App\Services\Reports\LeadReport;
use App\Services\Reports\ReportFilters;
use App\Services\Reports\ReportTables;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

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

it('counts days in the organization\'s timezone, not the server\'s', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-16 12:00', 'Asia/Kolkata'));
    Lead::factory()->create(['received_at' => CarbonImmutable::parse('2026-12-16 01:30', 'Asia/Kolkata')->utc()]);
    Lead::factory()->create(['received_at' => CarbonImmutable::parse('2026-12-15 23:59', 'Asia/Kolkata')->utc()]);
    $report = app(LeadReport::class);

    expect($report->daily(ReportFilters::fromArray(['startDate' => '2026-12-15', 'endDate' => '2026-12-16'])))->toBe(['2026-12-15' => 1, '2026-12-16' => 1])
        ->and($report->totals(ReportFilters::fromArray(['startDate' => '2026-12-16', 'endDate' => '2026-12-16']))['received'])->toBe(1)
        ->and($report->totals(ReportFilters::today())['received'])->toBe(1);
});

it('moves leads to the right local day across a daylight-saving change', function () {
    $this->organization->update(['timezone' => 'Europe/London']);
    $this->travelTo(CarbonImmutable::parse('2026-04-02 12:00', 'Europe/London'));
    Lead::factory()->create(['received_at' => CarbonImmutable::parse('2026-03-28 23:30', 'UTC')]);
    Lead::factory()->create(['received_at' => CarbonImmutable::parse('2026-03-29 00:30', 'UTC')]);
    Lead::factory()->create(['received_at' => CarbonImmutable::parse('2026-03-29 23:30', 'UTC')]);

    $daily = app(LeadReport::class)->daily(ReportFilters::fromArray(['startDate' => '2026-03-28', 'endDate' => '2026-03-30']));

    expect($daily)->toBe(['2026-03-28' => 1, '2026-03-29' => 1, '2026-03-30' => 1]);
});

it('exports a lead list with masked contacts, neutralised formulas and an audit entry', function () {
    $user = User::factory()->role(UserRole::Analyst)->create();
    $this->actingAs($user);
    Lead::factory()->for(Contact::factory()->withMobile('9876543210'))->create(['customer_name' => '=HYPERLINK("http://evil.test")']);

    $component = Livewire::test(Reports::class)
        ->callAction('export', data: ['report' => 'leads', 'format' => 'csv', 'include_contact' => true])
        ->assertFileDownloaded();

    $csv = downloadedCsv($component);

    expect($csv)->toContain('******3210')
        ->not->toContain('9876543210')
        ->toContain("'=HYPERLINK")
        ->and(AuditLog::query()->where('action', 'report.exported')->sole()->properties)
        ->toMatchArray(['report' => 'leads', 'include_contact' => false]);
});

it('exports every lead once, in the order received, across pages with equal times', function () {
    $this->freezeSecond();
    $source = LeadSource::factory()->create();
    Lead::factory()->count(502)->for($source, 'source')
        ->sequence(fn (Sequence $sequence): array => ['received_at' => now()->subMinutes(600 - min($sequence->index, 498))])
        ->create();
    $expected = Lead::query()->orderBy('received_at')->orderBy('id')->pluck('reference')->all();

    $path = app(ReportTables::class)->toFile(ReportType::Leads, ReportFilters::fromArray(['startDate' => now()->subDay()->toDateString(), 'endDate' => now()->toDateString()]), ReportFormat::Csv);
    $handle = fopen($path, 'r');
    fgetcsv($handle);
    $exported = [];

    while (($row = fgetcsv($handle)) !== false) {
        $exported[] = $row[0];
    }

    fclose($handle);
    unlink($path);

    expect($exported)->toBe($expected);
});

it('exports to Excel by default, text as text and numbers as numbers', function () {
    $this->actingAs(User::factory()->role(UserRole::Analyst)->create());
    Lead::factory()->for(Contact::factory()->withMobile('9876543210'))->create(['customer_name' => '=HYPERLINK("http://evil.test")', 'requested_amount' => 500000]);

    $component = Livewire::test(Reports::class)
        ->callAction('export', data: ['report' => 'leads'])
        ->assertFileDownloaded();

    $path = tempnam(sys_get_temp_dir(), 'test-xlsx-');
    file_put_contents($path, downloadedCsv($component));
    $zip = new ZipArchive;
    $zip->open($path);
    $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
    $zip->close();
    unlink($path);

    expect(data_get($component->effects, 'download.name'))->toEndWith('.xlsx')
        ->and($sheet)->not->toContain('<f>')
        ->toContain('t="inlineStr"><is><t>=HYPERLINK(&quot;http://evil.test&quot;)</t></is>')
        ->toContain('<v>500000</v>')
        ->toContain('******3210')
        ->not->toContain('9876543210')
        ->and(AuditLog::query()->where('action', 'report.exported')->sole()->properties['format'])->toBe('xlsx');
});

it('includes full contact details only when a permitted user asks for them', function () {
    $this->actingAs(User::factory()->role(UserRole::Operations)->create());
    Lead::factory()->for(Contact::factory()->withMobile('9876543210'))->create();

    $component = Livewire::test(Reports::class)
        ->callAction('export', data: ['report' => 'leads', 'format' => 'csv', 'include_contact' => true]);

    expect(downloadedCsv($component))->toContain('9876543210')
        ->and(AuditLog::query()->where('action', 'report.exported')->sole()->properties['include_contact'])->toBeTrue();
});

it('exports the summary by source', function () {
    $this->actingAs(User::factory()->role(UserRole::Operations)->create());
    $website = LeadSource::factory()->website()->create();
    Lead::factory()->count(2)->for($website, 'source')->create();

    $component = Livewire::test(Reports::class)
        ->callAction('export', data: ['report' => 'by_source', 'format' => 'csv']);

    $lines = array_map('str_getcsv', explode("\n", trim(ltrim(downloadedCsv($component), "\xEF\xBB\xBF"))));

    expect($lines[0][0])->toBe('Source')
        ->and($lines[1][0])->toBe('FynnEdge Website')
        ->and($lines[1][1])->toBe('2');
});

it('hides the export from roles without the export permission', function () {
    $this->actingAs(User::factory()->role(UserRole::Auditor)->create());

    Livewire::test(Reports::class)->assertActionHidden('export');
});

it('narrows the figures, the delivery table and the export to one client when asked', function () {
    $this->actingAs(User::factory()->role(UserRole::Analyst)->create());
    $acme = Workspace::factory()->create(['name' => 'Acme Homes']);
    $zeta = Workspace::factory()->create(['name' => 'Zeta Motors']);
    Lead::factory()->count(2)->sequence(['customer_name' => 'Asha Acme'], ['customer_name' => 'Arun Acme'])->create(['workspace_id' => $acme->id]);
    app(LeadDistributor::class)->queue(Lead::factory()->create(['workspace_id' => $zeta->id, 'customer_name' => 'Zoya Zeta']));
    $report = app(LeadReport::class);

    expect($report->totals(ReportFilters::fromArray(['workspaceId' => $acme->id]))['received'])->toBe(2)
        ->and($report->totals(ReportFilters::fromArray([]))['received'])->toBe(3)
        ->and($report->deliveryPerformance(ReportFilters::fromArray(['workspaceId' => $acme->id]))->sum('total'))->toBe(0)
        ->and($report->deliveryPerformance(ReportFilters::fromArray(['workspaceId' => $zeta->id]))->sum('total'))->toBe(1);

    $csv = downloadedCsv(Livewire::test(Reports::class)
        ->set('filters.workspaceId', $acme->id)
        ->callAction('export', data: ['report' => 'leads', 'format' => 'csv'])
        ->assertFileDownloaded());

    expect($csv)->toContain('Asha Acme')->toContain('Arun Acme')->not->toContain('Zoya Zeta');
});

it('does not widen a restricted member\'s figures through the client filter', function () {
    $own = Workspace::factory()->create();
    $other = Workspace::factory()->create();
    Lead::factory()->create(['workspace_id' => $own->id]);
    Lead::factory()->create(['workspace_id' => $other->id]);

    TenantContext::restrictToWorkspaces([$own->id]);

    expect(app(LeadReport::class)->totals(ReportFilters::fromArray(['workspaceId' => $other->id]))['received'])->toBe(0)
        ->and(app(LeadReport::class)->totals(ReportFilters::fromArray(['workspaceId' => $own->id]))['received'])->toBe(1);
});

it('offers the client filter only when there is more than one client to choose', function () {
    $this->actingAs(User::factory()->role(UserRole::Analyst)->create());

    Livewire::test(Reports::class)->assertFormFieldHidden('workspaceId');

    Workspace::factory()->create(['name' => 'Acme Homes']);

    Livewire::test(Reports::class)->assertFormFieldVisible('workspaceId');
});

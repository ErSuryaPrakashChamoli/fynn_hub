<?php

use App\Enums\ReportFormat;
use App\Enums\ReportFrequency;
use App\Enums\ReportType;
use App\Enums\UserRole;
use App\Filament\Resources\ReportSchedules\Pages\CreateReportSchedule;
use App\Filament\Resources\ReportSchedules\Pages\EditReportSchedule;
use App\Filament\Resources\ReportSchedules\Pages\ListReportSchedules;
use App\Filament\Resources\ReportSchedules\ReportScheduleResource;
use App\Mail\ScheduledReport;
use App\Models\CustomReport;
use App\Models\LeadSource;
use App\Models\LoanProduct;
use App\Models\ReportSchedule;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00', 'Asia/Kolkata'));
    $this->analyst = User::factory()->role(UserRole::Analyst)->create(['name' => 'Asha Rao']);
});

it('schedules a report for members who can see reports', function () {
    $colleague = User::factory()->role(UserRole::Operations)->create();

    Livewire::actingAs($this->analyst)
        ->test(CreateReportSchedule::class)
        ->fillForm([
            'name' => 'Monday sources',
            'report' => ReportType::BySource->value,
            'format' => ReportFormat::Csv->value,
            'frequency' => ReportFrequency::Weekly->value,
            'weekday' => 1,
            'send_hour' => 9,
            'recipient_user_ids' => [$this->analyst->id, $colleague->id],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(ReportSchedule::query()->sole())
        ->report->toBe(ReportType::BySource)
        ->format->toBe(ReportFormat::Csv)
        ->weekday->toBe(1)
        ->recipient_user_ids->toBe([$this->analyst->id, $colleague->id])
        ->created_by_user_id->toBe($this->analyst->id)
        ->and(ReportSchedule::query()->sole()->next_run_at->equalTo(CarbonImmutable::parse('2026-12-21 09:00', 'Asia/Kolkata')))->toBeTrue();
});

it('refuses recipients who cannot see reports, the lead list and a second report of the same name', function () {
    ReportSchedule::factory()->create(['name' => 'Taken']);

    Livewire::actingAs($this->analyst)
        ->test(CreateReportSchedule::class)
        ->fillForm([
            'name' => 'Taken',
            'report' => ReportType::Leads->value,
            'frequency' => ReportFrequency::Daily->value,
            'recipient_user_ids' => [User::factory()->role(UserRole::Employee)->create()->id],
        ])
        ->call('create')
        ->assertHasFormErrors(['report', 'recipient_user_ids.0']);

    Livewire::actingAs($this->analyst)
        ->test(CreateReportSchedule::class)
        ->fillForm(['name' => 'Taken', 'frequency' => ReportFrequency::Daily->value, 'recipient_user_ids' => [$this->analyst->id]])
        ->call('create')
        ->assertHasFormErrors(['name']);

    expect(ReportSchedule::query()->count())->toBe(1);
});

it('schedules a custom report, which is sent with its own filters', function () {
    $custom = CustomReport::factory()->create(['name' => 'Platforms']);

    Livewire::actingAs($this->analyst)
        ->test(CreateReportSchedule::class)
        ->assertFormFieldHidden('custom_report_id')
        ->fillForm([
            'name' => 'Daily platforms',
            'report' => ReportType::Custom->value,
            'frequency' => ReportFrequency::Daily->value,
            'recipient_user_ids' => [$this->analyst->id],
        ])
        ->assertFormFieldVisible('custom_report_id')
        ->assertFormFieldHidden('lead_source_id')
        ->call('create')
        ->assertHasFormErrors(['custom_report_id' => 'required'])
        ->fillForm(['custom_report_id' => $custom->id])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(ReportSchedule::query()->sole())->report->toBe(ReportType::Custom)->custom_report_id->toBe($custom->id);

    Livewire::actingAs($this->analyst)
        ->test(ListReportSchedules::class)
        ->assertSee('Custom report "Platforms", Excel');
});

it('keeps a custom report only for that type, and a source and product only for the others', function () {
    $custom = CustomReport::factory()->create();
    $source = LeadSource::factory()->create();
    $product = LoanProduct::factory()->create();
    $answers = ['name' => 'Either', 'format' => 'xlsx', 'frequency' => 'daily', 'send_hour' => 8, 'custom_report_id' => $custom->id, 'lead_source_id' => $source->id, 'loan_product_id' => $product->id];

    expect(ReportScheduleResource::normalise([...$answers, 'report' => ReportType::BySource->value]))
        ->toMatchArray(['custom_report_id' => null, 'lead_source_id' => $source->id, 'loan_product_id' => $product->id])
        ->and(ReportScheduleResource::normalise([...$answers, 'report' => ReportType::Custom]))
        ->toMatchArray(['custom_report_id' => $custom->id, 'lead_source_id' => null, 'loan_product_id' => null]);
});

it('stops and restarts sending, and moves the next sending when the timing changes', function () {
    $schedule = ReportSchedule::factory()->create(['recipient_user_ids' => [$this->analyst->id]]);

    Livewire::actingAs($this->analyst)
        ->test(EditReportSchedule::class, ['record' => $schedule->getRouteKey()])
        ->fillForm(['frequency' => ReportFrequency::Daily->value, 'send_hour' => 18])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($schedule->fresh())->weekday->toBeNull()
        ->and($schedule->fresh()->next_run_at->equalTo(CarbonImmutable::parse('2026-12-15 18:00', 'Asia/Kolkata')))->toBeTrue();

    Livewire::actingAs($this->analyst)
        ->test(ListReportSchedules::class)
        ->call('updateTableColumnState', 'is_active', (string) $schedule->id, false);

    expect($schedule->fresh())->is_active->toBeFalse()->next_run_at->toBeNull();
});

it('sends the latest report to the member who asks, and to nobody else', function () {
    Mail::fake();
    $schedule = ReportSchedule::factory()->create(['recipient_user_ids' => [User::factory()->role(UserRole::Owner)->create()->id]]);

    Livewire::actingAs($this->analyst)
        ->test(ListReportSchedules::class)
        ->callAction(TestAction::make('sendToMe')->table($schedule))
        ->assertNotified('Report sent to '.$this->analyst->email);

    Mail::assertSent(ScheduledReport::class, 1);
    Mail::assertSent(ScheduledReport::class, fn (ScheduledReport $mail): bool => $mail->hasTo($this->analyst->email) && $mail->period === '08 Dec 2026 – 14 Dec 2026');
    expect($schedule->fresh()->last_sent_at)->toBeNull();
});

it('is closed to members who cannot export reports', function () {
    $this->actingAs(User::factory()->role(UserRole::Auditor)->create())
        ->get(route('filament.admin.resources.report-schedules.index'))
        ->assertForbidden();
});

it('is closed to client users, who would otherwise see the organization\'s members and schedules', function () {
    $schedule = ReportSchedule::factory()->create();
    $this->actingAs(User::factory()->role(UserRole::Client)->create());

    $this->get(route('filament.admin.resources.report-schedules.index'))->assertForbidden();
    $this->get(route('filament.admin.resources.report-schedules.create'))->assertForbidden();
    $this->get(route('filament.admin.resources.report-schedules.edit', ['record' => $schedule]))->assertForbidden();
});

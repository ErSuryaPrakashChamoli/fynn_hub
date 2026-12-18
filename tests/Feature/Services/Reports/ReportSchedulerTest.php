<?php

use App\Enums\LeadChannel;
use App\Enums\ReportDimension;
use App\Enums\ReportFormat;
use App\Enums\ReportFrequency;
use App\Enums\ReportType;
use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Jobs\SendScheduledReport;
use App\Mail\ScheduledReport;
use App\Models\AuditLog;
use App\Models\CustomReport;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\ReportSchedule;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Reports\ReportScheduler;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Mailer\SentMessage;

uses(LazilyRefreshDatabase::class);

function istTime(string $time): CarbonImmutable
{
    return CarbonImmutable::parse($time, 'Asia/Kolkata');
}

/**
 * The scheduled reports the array mailer kept: recipient => attached CSV rows.
 *
 * @return array<string, list<list<string>>>
 */
function sentReportRows(): array
{
    return collect(app('mailer')->getSymfonyTransport()->messages())
        ->mapWithKeys(function (SentMessage $sent): array {
            $email = $sent->getOriginalMessage();
            $csv = ltrim((string) $email->getAttachments()[0]->getBody(), "\xEF\xBB\xBF");

            return [$email->getTo()[0]->getAddress() => array_map('str_getcsv', explode("\n", trim($csv)))];
        })
        ->all();
}

it('works out the next sending time in the organization\'s timezone', function (ReportFrequency $frequency, ?int $weekday, string $after, string $next) {
    $schedule = ReportSchedule::factory()->make(['frequency' => $frequency, 'weekday' => $weekday, 'send_hour' => 8]);

    expect(app(ReportScheduler::class)->nextRun($schedule, istTime($after))->toIso8601String())->toBe(istTime($next)->utc()->toIso8601String());
})->with([
    'later today' => [ReportFrequency::Daily, null, '2026-12-15 07:59', '2026-12-15 08:00'],
    'tomorrow, once the hour has come' => [ReportFrequency::Daily, null, '2026-12-15 08:00', '2026-12-16 08:00'],
    'next Monday' => [ReportFrequency::Weekly, 1, '2026-12-15 07:00', '2026-12-21 08:00'],
    'this Tuesday' => [ReportFrequency::Weekly, 2, '2026-12-15 07:00', '2026-12-15 08:00'],
    'the Tuesday after' => [ReportFrequency::Weekly, 2, '2026-12-15 09:00', '2026-12-22 08:00'],
    'the 1st of next month' => [ReportFrequency::Monthly, null, '2026-12-15 07:00', '2027-01-01 08:00'],
    'the 1st, later that day' => [ReportFrequency::Monthly, null, '2026-12-01 07:00', '2026-12-01 08:00'],
    'the 1st after, once the hour has come' => [ReportFrequency::Monthly, null, '2026-12-01 08:00', '2027-01-01 08:00'],
]);

it('covers the day, the 7 days or the month before the sending', function (ReportFrequency $frequency, string $runAt, string $from, string $until) {
    $filters = app(ReportScheduler::class)->period(ReportSchedule::factory()->make(['frequency' => $frequency]), istTime($runAt)->utc());

    expect($filters->from->format('Y-m-d H:i'))->toBe($from)
        ->and($filters->until->format('Y-m-d H:i:s'))->toBe($until)
        ->and($filters->from->getTimezone()->getName())->toBe('Asia/Kolkata');
})->with([
    'daily' => [ReportFrequency::Daily, '2026-12-15 08:00', '2026-12-14 00:00', '2026-12-14 23:59:59'],
    'weekly' => [ReportFrequency::Weekly, '2026-12-21 08:00', '2026-12-14 00:00', '2026-12-20 23:59:59'],
    'monthly' => [ReportFrequency::Monthly, '2027-01-01 08:00', '2026-12-01 00:00', '2026-12-31 23:59:59'],
]);

it('sends each recipient the report as they can see it, and records it', function () {
    config(['mail.default' => 'array']);
    $this->travelTo(istTime('2026-12-21 08:00'));
    $ours = Workspace::factory()->create();
    Lead::factory()->count(2)->create(['workspace_id' => $ours->id, 'received_at' => istTime('2026-12-15 10:00')->utc()]);
    Lead::factory()->create(['received_at' => istTime('2026-12-16 10:00')->utc()]);
    Lead::factory()->create(['received_at' => istTime('2026-12-21 07:00')->utc()]);
    $owner = User::factory()->role(UserRole::Owner)->create(['email' => 'owner@example.com']);
    $limited = User::factory()->role(UserRole::AccountManager, $this->organization, WorkspaceAccess::Selected)->create(['email' => 'limited@example.com']);
    $limited->memberships()->sole()->workspaces()->sync([$ours->id]);
    $noReports = User::factory()->role(UserRole::Employee)->create();
    $schedule = ReportSchedule::factory()->create(['name' => 'Weekly sources', 'format' => ReportFormat::Csv, 'recipient_user_ids' => [$owner->id, $limited->id, $noReports->id]]);
    $temporaryFiles = count(glob(sys_get_temp_dir().'/fli-csv-*') ?: []);

    $sent = app(ReportScheduler::class)->send($schedule, now()->toImmutable());

    $rows = sentReportRows();
    $received = fn (string $email): int => array_sum(array_map(fn (array $row): int => (int) $row[1], array_slice($rows[$email], 1)));

    expect($sent)->toBe(2)
        ->and(array_keys($rows))->toBe(['owner@example.com', 'limited@example.com'])
        ->and($rows['owner@example.com'][0][0])->toBe('Source')
        ->and($received('owner@example.com'))->toBe(3)
        ->and($received('limited@example.com'))->toBe(2)
        ->and(count(glob(sys_get_temp_dir().'/fli-csv-*') ?: []))->toBe($temporaryFiles)
        ->and($schedule->fresh())->last_sent_at->not->toBeNull()->last_error->toBeNull()
        ->and(AuditLog::query()->where('action', 'report.schedule_sent')->sole()->description)
        ->toBe('Sent scheduled report "Weekly sources" for 2026-12-14 to 2026-12-20 to 2 member(s)');
});

it('sends a custom report under its own name, with its own filters over the period', function () {
    Mail::fake();
    $this->travelTo(istTime('2026-12-21 08:00'));
    Lead::factory()->count(2)->create(['channel' => LeadChannel::Facebook, 'received_at' => istTime('2026-12-15 10:00')->utc()]);
    Lead::factory()->create(['channel' => LeadChannel::Website, 'received_at' => istTime('2026-12-15 10:00')->utc()]);
    Lead::factory()->create(['channel' => LeadChannel::Facebook, 'received_at' => istTime('2026-12-21 07:00')->utc()]);
    $custom = CustomReport::factory()->create(['name' => 'Facebook by platform', 'dimension' => ReportDimension::Platform, 'metrics' => ['leads'], 'filters' => ['channel' => 'facebook']]);
    $schedule = ReportSchedule::factory()->create([
        'report' => ReportType::Custom,
        'custom_report_id' => $custom->id,
        'format' => ReportFormat::Csv,
        'lead_source_id' => LeadSource::factory()->create()->id,
        'recipient_user_ids' => [User::factory()->role(UserRole::Owner)->create()->id],
    ]);

    expect(app(ReportScheduler::class)->send($schedule, now()->toImmutable()))->toBe(1);
    Mail::assertSent(ScheduledReport::class, fn (ScheduledReport $mail): bool => $mail->reportLabel === 'Facebook by platform'
        && $mail->period === '14 Dec 2026 – 20 Dec 2026'
        && $mail->filename === 'fynnhub-facebook-by-platform-2026-12-14-to-2026-12-20.csv'
        && array_map(str_getcsv(...), explode("\n", trim(ltrim($mail->contents, "\xEF\xBB\xBF")))) === [['Platform', 'Leads'], [LeadChannel::Facebook->getLabel(), '2'], ['Total', '2']]);
});

it('says so when nobody on the list may receive the report any more', function () {
    Mail::fake();
    $leftTheTeam = User::factory()->role(UserRole::Owner)->create();
    $leftTheTeam->memberships()->update(['is_active' => false]);
    $schedule = ReportSchedule::factory()->create(['recipient_user_ids' => [User::factory()->role(UserRole::Employee)->create()->id, $leftTheTeam->id]]);

    expect(app(ReportScheduler::class)->send($schedule, now()->toImmutable()))->toBe(0)
        ->and($schedule->fresh()->last_error)->toBe('Nobody to send to: no recipient can see reports any more.');
    Mail::assertNothingSent();
});

it('never sends the lead list, which carries customers\' details', function () {
    Mail::fake();
    $schedule = ReportSchedule::factory()->create(['report' => ReportType::Leads, 'recipient_user_ids' => [User::factory()->role(UserRole::Owner)->create()->id]]);

    expect(app(ReportScheduler::class)->send($schedule, now()->toImmutable()))->toBe(0);
    Mail::assertNothingSent();
});

it('queues each due report once, for the time it was due', function () {
    Queue::fake();
    $this->travelTo(istTime('2026-12-21 08:03'));
    $due = ReportSchedule::factory()->create(['next_run_at' => istTime('2026-12-21 08:00')->utc()]);
    ReportSchedule::factory()->create(['next_run_at' => istTime('2026-12-21 09:00')->utc()]);
    ReportSchedule::factory()->create(['next_run_at' => istTime('2026-12-21 08:00')->utc(), 'is_active' => false]);

    $this->artisan('fynnhub:reports-send')->assertSuccessful();
    $this->artisan('fynnhub:reports-send')->assertSuccessful();

    Queue::assertPushed(SendScheduledReport::class, 1);
    Queue::assertPushed(SendScheduledReport::class, fn (SendScheduledReport $job): bool => $job->scheduleId === $due->id
        && CarbonImmutable::parse($job->runAt)->equalTo(istTime('2026-12-21 08:00'))
        && $job->organizationId === $this->organization->id);
    expect($due->fresh()->next_run_at->equalTo(istTime('2026-12-28 08:00')))->toBeTrue();
});

it('sends nothing for a report switched off after it was queued', function () {
    Mail::fake();
    $schedule = ReportSchedule::factory()->create(['is_active' => false, 'recipient_user_ids' => [User::factory()->role(UserRole::Owner)->create()->id]]);

    (new SendScheduledReport($schedule->id, now()->toIso8601String()))->handle(app(ReportScheduler::class));

    Mail::assertNothingSent();
});

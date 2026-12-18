<?php

namespace App\Services\Reports;

use App\Enums\Permission;
use App\Enums\ReportFrequency;
use App\Enums\ReportType;
use App\Mail\ScheduledReport;
use App\Models\Membership;
use App\Models\ReportSchedule;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * When scheduled reports go out, what period they cover, and sending them:
 * each recipient gets the report as they could see it on the Reports page
 * (a member limited to some clients sees only those clients' leads).
 */
class ReportScheduler
{
    public function __construct(
        private ReportTables $tables,
        private AuditLogger $audit,
    ) {}

    /**
     * The first sending time after `$after`, in UTC. Days and hours follow
     * the organization's timezone.
     */
    public function nextRun(ReportSchedule $schedule, CarbonImmutable $after): CarbonImmutable
    {
        $local = $after->setTimezone(TenantContext::timezone());
        $at = $local->setTime($schedule->send_hour, 0);

        $next = match ($schedule->frequency) {
            ReportFrequency::Daily => $at->lte($local) ? $at->addDay() : $at,
            ReportFrequency::Weekly => $this->nextWeekday($at, $local, (int) ($schedule->weekday ?? 1)),
            ReportFrequency::Monthly => ($first = $at->startOfMonth()->setTime($schedule->send_hour, 0))->lte($local) ? $first->addMonthNoOverflow() : $first,
        };

        return $next->utc();
    }

    /**
     * The whole days a sending at `$runAt` covers: the day, the 7 days or
     * the calendar month before it. A custom report keeps its own filters.
     */
    public function period(ReportSchedule $schedule, CarbonImmutable $runAt): ReportFilters
    {
        $today = $runAt->setTimezone(TenantContext::timezone())->startOfDay();

        [$from, $until] = match ($schedule->frequency) {
            ReportFrequency::Daily => [$today->subDay(), $today->subDay()],
            ReportFrequency::Weekly => [$today->subDays(7), $today->subDay()],
            ReportFrequency::Monthly => [$today->subMonthNoOverflow()->startOfMonth(), $today->subMonthNoOverflow()->endOfMonth()->startOfDay()],
        };

        if ($schedule->report === ReportType::Custom && $schedule->customReport !== null) {
            return $schedule->customReport->reportFilters($from->toDateString(), $until->toDateString());
        }

        return new ReportFilters($from, $until->endOfDay(), $schedule->lead_source_id, $schedule->loan_product_id);
    }

    /**
     * Team members who may receive scheduled reports: active members of the
     * organization who can see reports.
     *
     * @return Collection<int, User>
     */
    public static function eligibleRecipients(): Collection
    {
        return Membership::query()
            ->where('organization_id', TenantContext::id())
            ->where('is_active', true)
            ->with(['user', 'customRole'])
            ->get()
            ->filter(fn (Membership $membership): bool => $membership->user?->is_active !== false && $membership->grants(Permission::ViewReports))
            ->map(fn (Membership $membership): ?User => $membership->user)
            ->filter()
            ->sortBy('name')
            ->values();
    }

    /**
     * Send the report for the period of `$runAt` to every recipient who may
     * still receive it, each with their own view of the data.
     *
     * @return int the number of members it was sent to
     */
    public function send(ReportSchedule $schedule, CarbonImmutable $runAt, ?User $only = null): int
    {
        if (! $schedule->report->schedulable()) {
            return 0;
        }

        $filters = $this->period($schedule, $runAt);
        $custom = $schedule->report === ReportType::Custom ? $schedule->customReport : null;
        $allowed = self::eligibleRecipients()->keyBy('id');
        $recipients = $only !== null
            ? collect([$allowed->get($only->getKey())])->filter()
            : collect($schedule->recipient_user_ids)->map(fn (mixed $id): ?User => $allowed->get((int) $id))->filter();
        $sent = 0;
        $errors = [];
        $restriction = TenantContext::workspaceIds();

        foreach ($recipients as $user) {
            $membership = Membership::query()->where('organization_id', TenantContext::id())->where('user_id', $user->getKey())->first();
            $path = null;

            try {
                TenantContext::restrictToWorkspaces($membership?->visibleWorkspaceIds());
                $path = $this->tables->toFile($schedule->report, $filters, $schedule->format, $custom);

                Mail::to($user)->send(new ScheduledReport(
                    $schedule->name,
                    $custom?->name ?? $schedule->report->getLabel(),
                    $filters->from->format('d M Y').($filters->from->isSameDay($filters->until) ? '' : ' – '.$filters->until->format('d M Y')),
                    (string) TenantContext::organization()?->name,
                    (string) file_get_contents($path),
                    $this->tables->filename($schedule->report, $filters, $schedule->format, $custom),
                    $schedule->format,
                ));

                $sent++;
            } catch (Throwable $exception) {
                Log::warning('Scheduled report not sent', ['schedule' => $schedule->getKey(), 'user' => $user->getKey(), 'error' => $exception->getMessage()]);
                $errors[] = $user->name.': '.$exception->getMessage();
            } finally {
                TenantContext::restrictToWorkspaces($restriction);

                if ($path !== null && is_file($path)) {
                    unlink($path);
                }
            }
        }

        if ($only === null) {
            $schedule->forceFill([
                'last_sent_at' => now(),
                'last_error' => $errors === [] ? ($recipients->isEmpty() ? 'Nobody to send to: no recipient can see reports any more.' : null) : mb_substr(implode('; ', $errors), 0, 500),
            ])->save();

            $this->audit->log('report.schedule_sent', 'Sent scheduled report "'.$schedule->name.'" for '.$filters->from->toDateString().' to '.$filters->until->toDateString().' to '.$sent.' member(s)', $schedule, ['filters' => $filters->toArray(), 'sent' => $sent, 'failed' => count($errors)]);
        }

        return $sent;
    }

    private function nextWeekday(CarbonImmutable $at, CarbonImmutable $local, int $weekday): CarbonImmutable
    {
        $candidate = $at->addDays(($weekday - $at->dayOfWeekIso + 7) % 7);

        return $candidate->lte($local) ? $candidate->addWeek() : $candidate;
    }
}

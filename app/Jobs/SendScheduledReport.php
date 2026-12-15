<?php

namespace App\Jobs;

use App\Models\ReportSchedule;
use App\Services\Reports\ReportScheduler;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Sends one scheduled report for the sending time it was claimed for, so a
 * late run still covers the intended period. Not retried: a retry would
 * email the members who already received it again.
 */
class SendScheduledReport implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public ?int $organizationId;

    public function __construct(public int $scheduleId, public string $runAt)
    {
        $this->organizationId = TenantContext::id();
    }

    public function handle(ReportScheduler $scheduler): void
    {
        TenantContext::run($this->organizationId, function () use ($scheduler): void {
            $schedule = ReportSchedule::query()->find($this->scheduleId);

            if ($schedule !== null && $schedule->is_active) {
                $scheduler->send($schedule, CarbonImmutable::parse($this->runAt));
            }
        });
    }

    /**
     * @return list<string>
     */
    public function tags(): array
    {
        return ['report-schedule:'.$this->scheduleId, 'organization:'.$this->organizationId];
    }
}

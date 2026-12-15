<?php

namespace App\Console\Commands;

use App\Jobs\SendScheduledReport;
use App\Models\Organization;
use App\Models\ReportSchedule;
use App\Services\Reports\ReportScheduler;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('fynnhub:reports-send')]
#[Description('Queue the scheduled reports that are due')]
class SendScheduledReports extends Command
{
    /**
     * Each due schedule is claimed by moving its next sending time on, so
     * two overlapping runs cannot send the same report twice.
     */
    public function handle(ReportScheduler $scheduler): int
    {
        $queued = 0;

        TenantContext::each(function (Organization $organization) use ($scheduler, &$queued): void {
            ReportSchedule::query()
                ->where('is_active', true)
                ->where('next_run_at', '<=', now()->utc())
                ->orderBy('next_run_at')
                ->get()
                ->each(function (ReportSchedule $schedule) use ($scheduler, &$queued): void {
                    $due = $schedule->next_run_at->toImmutable();
                    $claimed = ReportSchedule::query()
                        ->whereKey($schedule->getKey())
                        ->where('next_run_at', $schedule->getRawOriginal('next_run_at'))
                        ->update(['next_run_at' => $scheduler->nextRun($schedule, now()->toImmutable()), 'updated_at' => now()]);

                    if ($claimed === 1) {
                        SendScheduledReport::dispatch($schedule->getKey(), $due->toIso8601String());
                        $queued++;
                    }
                });
        });

        $this->components->info("{$queued} scheduled report(s) queued.");

        return self::SUCCESS;
    }
}

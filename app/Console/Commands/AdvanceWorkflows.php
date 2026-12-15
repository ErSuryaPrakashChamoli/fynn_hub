<?php

namespace App\Console\Commands;

use App\Enums\Feature;
use App\Enums\WorkflowRunStatus;
use App\Enums\WorkflowStatus;
use App\Jobs\AdvanceWorkflowRun;
use App\Models\Organization;
use App\Models\WorkflowRun;
use App\Services\Platform\Entitlements;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('fynnhub:workflows-run')]
#[Description('Queue the workflow runs whose next step is due')]
class AdvanceWorkflows extends Command
{
    /**
     * Runs queued per organization each minute; the rest wait a minute.
     */
    public const int BatchPerOrganization = 1000;

    public function handle(Entitlements $entitlements): int
    {
        $queued = 0;

        TenantContext::each(function (Organization $organization) use ($entitlements, &$queued): void {
            if (! $entitlements->allows(Feature::MarketingAutomation)) {
                return;
            }

            WorkflowRun::query()
                ->where('status', WorkflowRunStatus::Active)
                ->where('next_run_at', '<=', now()->utc())
                ->whereHas('workflow', fn ($query) => $query->where('status', WorkflowStatus::Active))
                ->orderBy('next_run_at')
                ->limit(self::BatchPerOrganization)
                ->pluck('id')
                ->each(function (int $id) use (&$queued): void {
                    AdvanceWorkflowRun::dispatch($id);
                    $queued++;
                });
        });

        $this->components->info("{$queued} workflow run(s) queued.");

        return self::SUCCESS;
    }
}

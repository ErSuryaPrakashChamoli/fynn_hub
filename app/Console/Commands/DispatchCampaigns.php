<?php

namespace App\Console\Commands;

use App\Enums\CampaignStatus;
use App\Jobs\ProcessCampaign;
use App\Models\Campaign;
use App\Models\Organization;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('fynnhub:campaigns-dispatch')]
#[Description('Queue the campaigns that are due to start or to send their next batch')]
class DispatchCampaigns extends Command
{
    public function handle(): int
    {
        $dispatched = 0;

        TenantContext::each(function (Organization $organization) use (&$dispatched): void {
            Campaign::query()
                ->where(fn ($query) => $query
                    ->where(fn ($query) => $query->where('status', CampaignStatus::Scheduled)->where('scheduled_for', '<=', now()->utc()))
                    ->orWhere(fn ($query) => $query->where('status', CampaignStatus::Sending)->where(fn ($query) => $query->whereNull('next_run_at')->orWhere('next_run_at', '<=', now()->utc()))))
                ->pluck('id')
                ->each(function (int $id) use (&$dispatched): void {
                    ProcessCampaign::dispatch($id);
                    $dispatched++;
                });
        });

        $this->components->info("{$dispatched} campaign(s) queued.");

        return self::SUCCESS;
    }
}

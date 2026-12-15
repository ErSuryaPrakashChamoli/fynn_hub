<?php

namespace App\Jobs;

use App\Models\Campaign;
use App\Services\Marketing\CampaignManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Sends a campaign's next batch. The scheduler queues it every minute for
 * each campaign that is due (`fynnhub:campaigns-dispatch`); one at a time
 * per campaign.
 */
class ProcessCampaign implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 70;

    public int $uniqueFor = 120;

    public ?int $organizationId;

    public function __construct(public int $campaignId)
    {
        $this->organizationId = TenantContext::id();
        $this->onQueue('marketing');
    }

    public function uniqueId(): string
    {
        return 'campaign:'.$this->campaignId;
    }

    public function handle(CampaignManager $campaigns): void
    {
        TenantContext::run($this->organizationId, function () use ($campaigns): void {
            $campaign = Campaign::query()->find($this->campaignId);

            if ($campaign !== null) {
                $campaigns->process($campaign);
            }
        });
    }

    /**
     * @return list<string>
     */
    public function tags(): array
    {
        return ['marketing', 'campaign:'.$this->campaignId, 'organization:'.$this->organizationId];
    }
}

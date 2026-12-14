<?php

namespace App\Console\Commands;

use App\Enums\Feature;
use App\Models\Organization;
use App\Services\Platform\Entitlements;
use App\Services\Social\PublishingEngine;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('fynnhub:publish-due')]
#[Description('Queue the social posts that are due')]
class PublishDueContent extends Command
{
    /**
     * Claims each due post once and queues it, for every organization whose
     * plan includes social publishing.
     */
    public function handle(PublishingEngine $engine, Entitlements $entitlements): int
    {
        TenantContext::each(function (Organization $organization) use ($engine, $entitlements): void {
            if (! $entitlements->allows(Feature::SocialPublishing, $organization)) {
                return;
            }

            $queued = $engine->dispatchDue();

            if ($queued > 0) {
                $this->components->info("{$organization->name}: {$queued} posts queued.");
            }
        });

        return self::SUCCESS;
    }
}

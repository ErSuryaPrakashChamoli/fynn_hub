<?php

namespace App\Console\Commands;

use App\Enums\Feature;
use App\Enums\ReputationPlatform;
use App\Models\Organization;
use App\Models\ReputationSource;
use App\Services\Meta\MetaComments;
use App\Services\Meta\MetaGraphClient;
use App\Services\Platform\Entitlements;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('fynnhub:meta-comments')]
#[Description('Read new comments and mentions of Facebook and Instagram review sources connected to a Meta Page')]
class SyncMetaComments extends Command
{
    public function handle(MetaGraphClient $graph, MetaComments $comments, Entitlements $entitlements): int
    {
        if (! $graph->isConfigured()) {
            $this->components->info('Meta is not configured; nothing to read.');

            return self::SUCCESS;
        }

        TenantContext::each(function (Organization $organization) use ($comments, $entitlements): void {
            if (! $entitlements->allows(Feature::Reputation, $organization)) {
                return;
            }

            ReputationSource::query()
                ->whereIn('platform', [ReputationPlatform::Facebook, ReputationPlatform::Instagram])
                ->where('is_active', true)
                ->whereNotNull('meta_page_id')
                ->orderBy('id')
                ->each(function (ReputationSource $source) use ($comments): void {
                    $recorded = $comments->import($source);

                    $recorded === null
                        ? $this->components->warn("{$source->name}: {$source->meta_last_error}")
                        : $this->components->info("{$source->name}: {$recorded} new comments and mentions.");
                });
        });

        return self::SUCCESS;
    }
}

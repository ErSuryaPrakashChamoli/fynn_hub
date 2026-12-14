<?php

namespace App\Console\Commands;

use App\Enums\Feature;
use App\Enums\SocialAccountStatus;
use App\Models\Organization;
use App\Models\SocialAccount;
use App\Services\Platform\Entitlements;
use App\Services\Social\PublishingEngine;
use App\Services\Social\SocialAccountManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('fynnhub:social-sync')]
#[Description('Check that social accounts can still post and refresh the engagement of recent posts')]
class SyncSocialAccounts extends Command
{
    public function handle(SocialAccountManager $accounts, PublishingEngine $engine, Entitlements $entitlements): int
    {
        TenantContext::each(function (Organization $organization) use ($accounts, $engine, $entitlements): void {
            if (! $entitlements->allows(Feature::SocialPublishing, $organization)) {
                return;
            }

            $needAttention = 0;

            SocialAccount::query()->where('status', '!=', SocialAccountStatus::Disabled)->each(function (SocialAccount $account) use ($accounts, &$needAttention): void {
                if ($accounts->check($account) === SocialAccountStatus::NeedsAttention) {
                    $needAttention++;
                }
            });

            $refreshed = $engine->refreshInsights();

            $this->components->info("{$organization->name}: {$needAttention} accounts need attention; engagement refreshed for {$refreshed} posts.");
        });

        return self::SUCCESS;
    }
}

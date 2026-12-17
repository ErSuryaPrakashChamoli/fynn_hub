<?php

namespace App\Console\Commands;

use App\Enums\Feature;
use App\Enums\ReputationPlatform;
use App\Models\Organization;
use App\Models\ReputationSource;
use App\Services\Google\GoogleBusinessReviews;
use App\Services\Google\GoogleOAuth;
use App\Services\Platform\Entitlements;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('fynnhub:google-reviews')]
#[Description('Read new and changed reviews of review sources connected to a Google Business Profile location')]
class SyncGoogleReviews extends Command
{
    public function handle(GoogleOAuth $oauth, GoogleBusinessReviews $reviews, Entitlements $entitlements): int
    {
        if (! $oauth->isConfigured()) {
            $this->components->info('Google sign-in is not configured; nothing to read.');

            return self::SUCCESS;
        }

        TenantContext::each(function (Organization $organization) use ($reviews, $entitlements): void {
            if (! $entitlements->allows(Feature::Reputation, $organization)) {
                return;
            }

            ReputationSource::query()
                ->where('platform', ReputationPlatform::Google)
                ->where('is_active', true)
                ->whereNotNull('google_connection_id')
                ->whereNotNull('gbp_location')
                ->orderBy('id')
                ->each(function (ReputationSource $source) use ($reviews): void {
                    $recorded = $reviews->import($source);

                    $recorded === null
                        ? $this->components->warn("{$source->name}: {$source->gbp_last_error}")
                        : $this->components->info("{$source->name}: {$recorded} new reviews.");
                });
        });

        return self::SUCCESS;
    }
}

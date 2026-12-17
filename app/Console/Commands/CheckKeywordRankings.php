<?php

namespace App\Console\Commands;

use App\Enums\Feature;
use App\Models\Organization;
use App\Models\SeoProject;
use App\Services\Platform\Entitlements;
use App\Services\Seo\RankChecks;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

#[Signature('fynnhub:seo-rankings')]
#[Description('Read back the keyword position checks that are done and send today\'s, for SEO projects with daily checks')]
class CheckKeywordRankings extends Command
{
    public function handle(RankChecks $checks, Entitlements $entitlements): int
    {
        if (! $checks->isAvailable()) {
            $this->components->info('No rank-check provider is configured; positions come from imports.');

            return self::SUCCESS;
        }

        TenantContext::each(function (Organization $organization) use ($checks, $entitlements): void {
            if (! $entitlements->allows(Feature::Seo, $organization)) {
                return;
            }

            SeoProject::query()
                ->where('is_active', true)
                ->whereNotNull('rank_location')
                ->orderBy('id')
                ->each(function (SeoProject $project) use ($checks): void {
                    $result = $checks->run($project);

                    filled($project->rank_last_error)
                        ? $this->components->warn("{$project->name}: {$project->rank_last_error}")
                        : $this->components->info("{$project->name}: {$result['checked']} ".Str::plural('position', $result['checked'])." read, {$result['sent']} ".Str::plural('check', $result['sent'])." sent, {$result['failed']} failed.");
                });
        });

        return self::SUCCESS;
    }
}

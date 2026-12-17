<?php

namespace App\Console\Commands;

use App\Enums\Feature;
use App\Models\Organization;
use App\Models\SeoProject;
use App\Services\Platform\Entitlements;
use App\Services\Seo\SeoProjects;
use App\Services\Seo\SeoSpeedChecks;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

#[Signature('fynnhub:seo-checks')]
#[Description('Start the site audits and PageSpeed checks that active SEO projects are due')]
class SeoScheduledChecks extends Command
{
    public function handle(SeoProjects $projects, SeoSpeedChecks $speed, Entitlements $entitlements): int
    {
        $checkSpeed = filled(config('fynnhub.seo.pagespeed_key'));

        TenantContext::each(function (Organization $organization) use ($projects, $speed, $entitlements, $checkSpeed): void {
            if (! $entitlements->allows(Feature::Seo, $organization)) {
                return;
            }

            SeoProject::query()->where('is_active', true)->orderBy('id')->each(function (SeoProject $project) use ($projects, $speed, $checkSpeed): void {
                try {
                    if ($projects->auditIsDue($project)) {
                        $projects->requestAudit($project, null);
                        $this->components->info("{$project->domain}: audit started.");
                    }

                    if ($checkSpeed && $speed->isDue($project)) {
                        $speed->request($project);
                        $this->components->info("{$project->domain}: speed check queued.");
                    }
                } catch (ValidationException $exception) {
                    $this->components->warn("{$project->domain}: ".collect($exception->errors())->flatten()->first());
                }
            });
        });

        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Enums\Feature;
use App\Models\Organization;
use App\Models\SeoProject;
use App\Models\Website;
use App\Services\Google\GoogleAnalyticsImport;
use App\Services\Google\GoogleOAuth;
use App\Services\Google\SearchConsoleImport;
use App\Services\Platform\Entitlements;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('fynnhub:google-imports {--days=5 : How many past days to read again}')]
#[Description('Import the daily figures of websites connected to Google Analytics and SEO projects connected to Search Console')]
class ImportGoogleReports extends Command
{
    public function handle(GoogleOAuth $oauth, GoogleAnalyticsImport $analytics, SearchConsoleImport $searchConsole, Entitlements $entitlements): int
    {
        if (! $oauth->isConfigured()) {
            $this->components->info('Google sign-in is not configured; nothing to import.');

            return self::SUCCESS;
        }

        $days = max(1, min(90, (int) $this->option('days')));

        TenantContext::each(function (Organization $organization) use ($analytics, $searchConsole, $entitlements, $days): void {
            $until = CarbonImmutable::now($organization->timezone ?? (string) config('app.timezone'))->startOfDay()->subDay();
            $from = $until->subDays($days - 1);

            if ($entitlements->allows(Feature::WebsiteAnalytics, $organization)) {
                Website::query()->where('is_active', true)->whereNotNull('google_connection_id')->whereNotNull('ga4_property_id')->orderBy('id')
                    ->each(function (Website $website) use ($analytics, $from, $until): void {
                        $stored = $analytics->import($website, $from, $until);

                        $stored === null
                            ? $this->components->warn("{$website->name}: {$website->ga4_last_error}")
                            : $this->components->info("{$website->name}: {$stored} Google Analytics rows.");
                    });
            }

            if ($entitlements->allows(Feature::Seo, $organization)) {
                SeoProject::query()->where('is_active', true)->whereNotNull('google_connection_id')->whereNotNull('search_console_site')->orderBy('id')
                    ->each(function (SeoProject $project) use ($searchConsole, $from, $until): void {
                        $stored = $searchConsole->import($project, $from, $until);

                        $stored === null
                            ? $this->components->warn("{$project->name}: {$project->search_console_last_error}")
                            : $this->components->info("{$project->name}: {$stored} Search Console days.");
                    });
            }
        });

        return self::SUCCESS;
    }
}

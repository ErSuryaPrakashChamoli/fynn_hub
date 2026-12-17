<?php

namespace App\Jobs;

use App\Models\SeoProject;
use App\Models\Website;
use App\Services\Google\GoogleAnalyticsImport;
use App\Services\Google\SearchConsoleImport;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Imports the last days of a website's Google Analytics figures or an SEO
 * project's Search Console figures on the long-running queue, after it is
 * connected or when a member asks for it (up to 90 days of requests).
 */
class ImportGoogleFigures implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public const string Analytics = 'analytics';

    public const string SearchConsole = 'search_console';

    public int $tries = 1;

    public int $timeout = 600;

    public int $uniqueFor = 900;

    public function __construct(public string $kind, public int $id, public int $days)
    {
        $this->onQueue('sync');
    }

    public function uniqueId(): string
    {
        return 'google-import:'.$this->kind.':'.$this->id;
    }

    public function handle(GoogleAnalyticsImport $analytics, SearchConsoleImport $searchConsole): void
    {
        $record = $this->kind === self::Analytics
            ? Website::query()->withoutGlobalScopes()->find($this->id)
            : SeoProject::query()->withoutGlobalScopes()->find($this->id);

        if ($record === null) {
            return;
        }

        TenantContext::run($record->organization_id, function () use ($record, $analytics, $searchConsole): void {
            $until = CarbonImmutable::now(TenantContext::timezone())->startOfDay()->subDay();
            $from = $until->subDays(max(1, min(90, $this->days)) - 1);

            $record instanceof Website
                ? $analytics->import($record, $from, $until)
                : $searchConsole->import($record, $from, $until);
        });
    }
}

<?php

namespace App\Services\Google;

use App\Enums\AlertSeverity;
use App\Enums\Integration;
use App\Enums\SearchConsoleDimension;
use App\Jobs\ImportGoogleFigures;
use App\Models\GoogleConnection;
use App\Models\SearchConsoleDay;
use App\Models\SearchConsoleRow;
use App\Models\SeoProject;
use App\Services\Monitoring\AlertManager;
use App\Services\Outbound\RemoteResponse;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * An SEO project's Google Search figures from its Search Console property,
 * read with a connected Google account: clicks, impressions and average
 * position per day, and each day's most clicked queries and pages. Search
 * Console has a day's final figures after two to three days, so each
 * import reads the last few days again and replaces them.
 */
class SearchConsoleImport
{
    /**
     * Most days read in one import.
     */
    private const int MaxDays = 90;

    public function __construct(
        private GoogleApi $api,
        private AlertManager $alerts,
    ) {}

    /**
     * The Search Console properties the account can use, or why they could
     * not be listed.
     *
     * @return array{sites: array<string, string>, error: ?string}
     */
    public function sites(GoogleConnection $connection): array
    {
        try {
            $response = $this->api->get($connection, GoogleConnection::SearchConsoleScope, 'search_console_sites', rtrim((string) config('fynnhub.google.search_console_url'), '/').'/sites');
        } catch (GoogleOAuthException $exception) {
            return ['sites' => [], 'error' => $exception->getMessage()];
        }

        if (! $response->successful()) {
            return ['sites' => [], 'error' => 'Search Console did not list the properties: '.GoogleApi::reason($response)];
        }

        $sites = [];

        foreach ((array) $response->get('siteEntry', []) as $entry) {
            $site = (string) data_get($entry, 'siteUrl', '');

            if (self::isSite($site) && data_get($entry, 'permissionLevel') !== 'siteUnverifiedUser') {
                $sites[$site] = $site;
            }
        }

        ksort($sites);

        return ['sites' => $sites, 'error' => null];
    }

    /**
     * The properties as listed in the last five minutes, for forms that ask
     * again on every change.
     *
     * @return array{sites: array<string, string>, error: ?string}
     */
    public function cachedSites(GoogleConnection $connection): array
    {
        $key = 'google.search-console-sites.'.$connection->getKey();
        $cached = Cache::get($key);

        if (is_array($cached)) {
            return ['sites' => $cached, 'error' => null];
        }

        $answer = $this->sites($connection);

        if ($answer['error'] === null) {
            Cache::put($key, $answer['sites'], 300);
        }

        return $answer;
    }

    /**
     * Imports the project's search figures from a Search Console property
     * from now on, after checking that the account can read it, and fetches
     * the last 30 days.
     *
     * @throws ValidationException
     */
    public function connect(SeoProject $project, ?int $googleConnectionId, ?string $site): SeoProject
    {
        $connection = $googleConnectionId === null ? null : GoogleConnection::query()->find($googleConnectionId);
        $site = trim((string) $site);

        $problems = array_filter([
            'google_connection_id' => match (true) {
                $connection === null => 'Choose a Google account connected under Integrations → Google accounts.',
                ! $connection->isUsable(GoogleConnection::SearchConsoleScope) => $connection->label().' cannot be used for Search Console: connect it again under Integrations → Google accounts with that box ticked, or choose another.',
                default => null,
            },
            'search_console_site' => self::isSite($site) ? null : 'Enter the property as Search Console names it: sc-domain:example.com for a domain property, or the address with https:// and a closing slash for a URL-prefix property.',
        ]);

        if ($problems !== []) {
            throw ValidationException::withMessages($problems);
        }

        $until = CarbonImmutable::today()->subDays(3);
        $check = $this->query($connection, $site, $until->subDays(6), $until, ['date'], 1);
        $problem = match (true) {
            ! $check instanceof RemoteResponse => $check,
            $check->successful() => null,
            GoogleApi::isTemporary($check) => 'Search Console could not answer now ('.($check->status ?? 'no answer').': '.GoogleApi::reason($check).'). Try again in a few minutes.',
            default => $this->describe($check, $site, $connection),
        };

        if ($problem !== null) {
            throw ValidationException::withMessages(['search_console_site' => $problem]);
        }

        $project->forceFill([
            'google_connection_id' => $connection->getKey(),
            'search_console_site' => $site,
            'search_console_last_error' => null,
        ])->save();

        ImportGoogleFigures::dispatch(ImportGoogleFigures::SearchConsole, $project->getKey(), 30)->afterCommit();

        return $project;
    }

    /**
     * Stops importing; figures already imported stay.
     */
    public function disconnect(SeoProject $project): void
    {
        $project->forceFill(['google_connection_id' => null, 'search_console_site' => null, 'search_console_last_error' => null])->save();
        $this->alerts->resolve($this->alertKey($project), 'Search Console is no longer imported for this project.');
    }

    /**
     * Reads the days from `from` to `until` (inclusive, Pacific days as
     * Search Console keeps them) and replaces what was stored for them.
     * Null when Google refused; the reason is kept on the project and
     * raised as an alert.
     */
    public function import(SeoProject $project, CarbonImmutable $from, CarbonImmutable $until): ?int
    {
        $connection = $project->googleConnection;
        $site = (string) $project->search_console_site;

        if (! $connection instanceof GoogleConnection || $site === '') {
            return null;
        }

        $from = $from->max($until->subDays(self::MaxDays - 1));
        $totals = $this->query($connection, $site, $from, $until, ['date'], 25_000);

        if (! $totals instanceof RemoteResponse || ! $totals->successful()) {
            return $this->failed($project, is_string($totals) ? $totals : $this->describe($totals, $site, $connection));
        }

        $days = [];
        $rows = [];

        foreach ((array) $totals->get('rows', []) as $row) {
            $day = (string) data_get($row, 'keys.0', '');

            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) === 1 && $day >= $from->toDateString() && $day <= $until->toDateString()) {
                $days[$day] = ['date' => $day, ...$this->figures($row)];
            }
        }

        foreach (array_keys($days) as $day) {
            foreach (SearchConsoleDimension::cases() as $dimension) {
                $answer = $this->query($connection, $site, CarbonImmutable::parse($day), CarbonImmutable::parse($day), [$dimension->value], (int) config('fynnhub.google.search_console_top_rows'));

                if (! $answer instanceof RemoteResponse || ! $answer->successful()) {
                    return $this->failed($project, is_string($answer) ? $answer : $this->describe($answer, $site, $connection));
                }

                foreach ((array) $answer->get('rows', []) as $row) {
                    $value = (string) data_get($row, 'keys.0', '');

                    if ($value !== '') {
                        $rows[$day."\n".$dimension->value."\n".$value] = ['date' => $day, 'dimension' => $dimension->value, 'value' => $value, 'value_hash' => SearchConsoleRow::hashOf($value), ...$this->figures($row)];
                    }
                }
            }
        }

        DB::transaction(function () use ($project, $from, $until, $days, $rows): void {
            $project->searchConsoleDays()->whereDate('date', '>=', $from->toDateString())->whereDate('date', '<=', $until->toDateString())->delete();
            $project->searchConsoleRows()->whereDate('date', '>=', $from->toDateString())->whereDate('date', '<=', $until->toDateString())->delete();
            $owner = ['organization_id' => $project->organization_id, 'seo_project_id' => $project->getKey(), 'created_at' => now(), 'updated_at' => now()];

            foreach (array_chunk(array_values($days), 500) as $chunk) {
                SearchConsoleDay::query()->insert(array_map(fn (array $day): array => $day + $owner, $chunk));
            }

            foreach (array_chunk(array_values($rows), 500) as $chunk) {
                SearchConsoleRow::query()->insert(array_map(fn (array $row): array => $row + $owner, $chunk));
            }

            $project->forceFill(['search_console_imported_at' => now(), 'search_console_last_error' => null])->save();
        });

        $this->alerts->resolve($this->alertKey($project), 'Search Console figures were imported.');

        return count($days);
    }

    /**
     * A property as Search Console names it: `sc-domain:` and a domain, or
     * an http(s) address ending in a slash.
     */
    public static function isSite(string $site): bool
    {
        return preg_match('/^sc-domain:[a-z0-9.-]+\.[a-z]{2,}$/i', $site) === 1
            || (preg_match('#^https?://[^/\s]+/(\S*/)?$#i', $site) === 1 && mb_strlen($site) <= 300);
    }

    /**
     * @param  list<string>  $dimensions
     * @return RemoteResponse|string the answer, or why the account cannot be used
     */
    private function query(GoogleConnection $connection, string $site, CarbonImmutable $from, CarbonImmutable $until, array $dimensions, int $rowLimit): RemoteResponse|string
    {
        try {
            return $this->api->post($connection, GoogleConnection::SearchConsoleScope, 'search_console_query', rtrim((string) config('fynnhub.google.search_console_url'), '/').'/sites/'.rawurlencode($site).'/searchAnalytics/query', [
                'startDate' => $from->toDateString(),
                'endDate' => $until->toDateString(),
                'dimensions' => $dimensions,
                'type' => 'web',
                'rowLimit' => $rowLimit,
            ]);
        } catch (GoogleOAuthException $exception) {
            return $exception->getMessage();
        }
    }

    /**
     * @return array{clicks: int, impressions: int, position: ?float}
     */
    private function figures(mixed $row): array
    {
        $position = data_get($row, 'position');

        return [
            'clicks' => (int) round((float) data_get($row, 'clicks', 0)),
            'impressions' => (int) round((float) data_get($row, 'impressions', 0)),
            'position' => is_numeric($position) ? round((float) $position, 2) : null,
        ];
    }

    private function describe(RemoteResponse $response, string $site, GoogleConnection $connection): string
    {
        return match (true) {
            $response->status === 403 => 'The Google account '.$connection->label().' cannot read the Search Console property '.$site.' ('.GoogleApi::reason($response).'). Add it as a user in Search Console → Settings → Users and permissions.',
            GoogleApi::isTemporary($response) => 'Search Console could not answer now ('.($response->status ?? 'no answer').': '.GoogleApi::reason($response).'). It is tried again on the next import.',
            default => 'Search Console refused the query ('.$response->status.': '.GoogleApi::reason($response).').',
        };
    }

    private function failed(SeoProject $project, string $reason): null
    {
        $project->forceFill(['search_console_last_error' => Str::limit($reason, 500, '')])->save();
        $this->alerts->raise(
            $this->alertKey($project),
            AlertSeverity::Warning,
            'Search Console figures were not imported',
            $project->name.': '.$reason,
            Integration::Google,
            ['seo_project' => $project->getKey()],
        );

        return null;
    }

    private function alertKey(SeoProject $project): string
    {
        return 'google.search_console.'.$project->getKey();
    }
}

<?php

namespace App\Services\Google;

use App\Enums\AlertSeverity;
use App\Enums\Integration;
use App\Jobs\ImportGoogleFigures;
use App\Models\GoogleAnalyticsDay;
use App\Models\GoogleConnection;
use App\Models\Website;
use App\Services\Monitoring\AlertManager;
use App\Services\Outbound\RemoteResponse;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * A website's figures from its GA4 property, read through the GA4 Data API
 * with a connected Google account: sessions, new users, page views,
 * engaged sessions and key events per day, channel group, source and
 * medium. Every import replaces the days it read, so figures GA4 revises
 * in its first days are corrected the next night. Users are not imported:
 * daily user counts cannot be added up over a period.
 */
class GoogleAnalyticsImport
{
    /**
     * Rows asked for per request; GA4 returns at most 250,000.
     */
    private const int PageSize = 10_000;

    /**
     * Requests per import at most (so 200,000 rows).
     */
    private const int MaxPages = 20;

    /**
     * Report dimension => stored column.
     *
     * @var array<string, string>
     */
    private const array Dimensions = [
        'date' => 'date',
        'sessionDefaultChannelGroup' => 'channel_group',
        'sessionSource' => 'source',
        'sessionMedium' => 'medium',
    ];

    /**
     * Report metric => stored column.
     *
     * @var array<string, string>
     */
    private const array Metrics = [
        'sessions' => 'sessions',
        'newUsers' => 'new_users',
        'screenPageViews' => 'page_views',
        'engagedSessions' => 'engaged_sessions',
        'keyEvents' => 'key_events',
    ];

    public function __construct(
        private GoogleApi $api,
        private AlertManager $alerts,
    ) {}

    /**
     * The GA4 properties the account can see, as property ID => label, or
     * why they could not be listed.
     *
     * @return array{properties: array<string, string>, error: ?string}
     */
    public function properties(GoogleConnection $connection): array
    {
        $properties = [];
        $pageToken = null;

        try {
            for ($page = 0; $page < 5; $page++) {
                $response = $this->api->get($connection, GoogleConnection::AnalyticsScope, 'ga4_properties', rtrim((string) config('fynnhub.google.analytics_admin_url'), '/').'/accountSummaries', array_filter(['pageSize' => 200, 'pageToken' => $pageToken]));

                if (! $response->successful()) {
                    return ['properties' => $properties, 'error' => 'Google Analytics did not list the properties: '.GoogleApi::reason($response)];
                }

                foreach ((array) $response->get('accountSummaries', []) as $account) {
                    foreach ((array) data_get($account, 'propertySummaries', []) as $property) {
                        $id = self::propertyId((string) data_get($property, 'property'));

                        if ($id !== null) {
                            $properties[$id] = Str::limit((string) data_get($property, 'displayName', $id), 100).' ('.$id.') · '.Str::limit((string) data_get($account, 'displayName', ''), 60);
                        }
                    }
                }

                $pageToken = $response->get('nextPageToken');

                if (! is_string($pageToken) || $pageToken === '') {
                    break;
                }
            }
        } catch (GoogleOAuthException $exception) {
            return ['properties' => $properties, 'error' => $exception->getMessage()];
        }

        return ['properties' => $properties, 'error' => null];
    }

    /**
     * The properties as listed in the last five minutes, for forms that ask
     * again on every change.
     *
     * @return array{properties: array<string, string>, error: ?string}
     */
    public function cachedProperties(GoogleConnection $connection): array
    {
        $key = 'google.ga4-properties.'.$connection->getKey();
        $cached = Cache::get($key);

        if (is_array($cached)) {
            return ['properties' => $cached, 'error' => null];
        }

        $answer = $this->properties($connection);

        if ($answer['error'] === null) {
            Cache::put($key, $answer['properties'], 300);
        }

        return $answer;
    }

    /**
     * Imports the website's figures from a GA4 property from now on, after
     * checking that the account can read it, and fetches the last 30 days.
     *
     * @throws ValidationException
     */
    public function connect(Website $website, ?int $googleConnectionId, ?string $property): Website
    {
        $connection = $googleConnectionId === null ? null : GoogleConnection::query()->find($googleConnectionId);
        $propertyId = self::propertyId((string) $property);

        $problems = array_filter([
            'google_connection_id' => match (true) {
                $connection === null => 'Choose a Google account connected under Integrations → Google accounts.',
                ! $connection->isUsable(GoogleConnection::AnalyticsScope) => $connection->label().' cannot be used for Google Analytics: connect it again under Integrations → Google accounts with that box ticked, or choose another.',
                default => null,
            },
            'ga4_property_id' => $propertyId === null ? 'The property ID is a number: in Google Analytics, Admin → Property settings.' : null,
        ]);

        if ($problems !== []) {
            throw ValidationException::withMessages($problems);
        }

        $check = $this->check($connection, $propertyId);

        if ($check !== null) {
            throw ValidationException::withMessages(['ga4_property_id' => $check]);
        }

        $website->forceFill([
            'google_connection_id' => $connection->getKey(),
            'ga4_property_id' => $propertyId,
            'ga4_property_name' => Str::limit(Str::before($this->cachedProperties($connection)['properties'][$propertyId] ?? '', ' ('.$propertyId.')'), 150, '') ?: null,
            'ga4_last_error' => null,
        ])->save();

        ImportGoogleFigures::dispatch(ImportGoogleFigures::Analytics, $website->getKey(), 30)->afterCommit();

        return $website;
    }

    /**
     * Stops importing; figures already imported stay.
     */
    public function disconnect(Website $website): void
    {
        $website->forceFill(['google_connection_id' => null, 'ga4_property_id' => null, 'ga4_property_name' => null, 'ga4_last_error' => null])->save();
        $this->alerts->resolve($this->alertKey($website), 'Google Analytics is no longer imported for this website.');
    }

    /**
     * Reads the days from `from` to `until` (inclusive, the property's own
     * days) and replaces what was stored for them. Null when Google
     * refused; the reason is kept on the website and raised as an alert.
     */
    public function import(Website $website, CarbonImmutable $from, CarbonImmutable $until): ?int
    {
        $connection = $website->googleConnection;

        if (! $connection instanceof GoogleConnection || blank($website->ga4_property_id)) {
            return null;
        }

        $rows = [];

        try {
            for ($page = 0; $page < self::MaxPages; $page++) {
                $response = $this->report($connection, (string) $website->ga4_property_id, $from, $until, self::PageSize, $page * self::PageSize);

                if (! $response->successful()) {
                    return $this->failed($website, $this->describe($response, (string) $website->ga4_property_id, $connection));
                }

                $this->collect($response, $from, $until, $rows);

                if (($page + 1) * self::PageSize >= (int) $response->get('rowCount', 0)) {
                    break;
                }
            }
        } catch (GoogleOAuthException $exception) {
            return $this->failed($website, $exception->getMessage());
        }

        DB::transaction(function () use ($website, $from, $until, $rows): void {
            $website->googleAnalyticsDays()->whereDate('date', '>=', $from->toDateString())->whereDate('date', '<=', $until->toDateString())->delete();

            foreach (array_chunk(array_values($rows), 500) as $chunk) {
                GoogleAnalyticsDay::query()->insert(array_map(fn (array $row): array => $row + [
                    'organization_id' => $website->organization_id,
                    'website_id' => $website->getKey(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ], $chunk));
            }

            $website->forceFill(['ga4_imported_at' => now(), 'ga4_last_error' => null])->save();
        });

        $this->alerts->resolve($this->alertKey($website), 'Google Analytics figures were imported.');

        return count($rows);
    }

    /**
     * A property ID from "123456789" or "properties/123456789".
     */
    public static function propertyId(string $value): ?string
    {
        $value = Str::after(trim($value), 'properties/');

        return preg_match('/^\d{1,20}$/', $value) === 1 ? $value : null;
    }

    /**
     * Null when the account can read the property, else why not.
     */
    private function check(GoogleConnection $connection, string $propertyId): ?string
    {
        try {
            $response = $this->report($connection, $propertyId, CarbonImmutable::yesterday(), CarbonImmutable::yesterday(), 1, 0);
        } catch (GoogleOAuthException $exception) {
            return $exception->getMessage();
        }

        return match (true) {
            $response->successful() => null,
            GoogleApi::isTemporary($response) => 'Google Analytics could not answer now ('.($response->status ?? 'no answer').': '.GoogleApi::reason($response).'). Try again in a few minutes.',
            default => $this->describe($response, $propertyId, $connection),
        };
    }

    /**
     * @throws GoogleOAuthException
     */
    private function report(GoogleConnection $connection, string $propertyId, CarbonImmutable $from, CarbonImmutable $until, int $limit, int $offset): RemoteResponse
    {
        return $this->api->post($connection, GoogleConnection::AnalyticsScope, 'ga4_report', rtrim((string) config('fynnhub.google.analytics_data_url'), '/').'/properties/'.$propertyId.':runReport', [
            'dateRanges' => [['startDate' => $from->toDateString(), 'endDate' => $until->toDateString()]],
            'dimensions' => array_map(fn (string $name): array => ['name' => $name], array_keys(self::Dimensions)),
            'metrics' => array_map(fn (string $name): array => ['name' => $name], array_keys(self::Metrics)),
            'limit' => (string) $limit,
            'offset' => (string) $offset,
        ]);
    }

    /**
     * Adds the report's rows to `$rows`, keyed by day, channel group, source
     * and medium (rows that become the same once shortened are added up).
     *
     * @param  array<string, array<string, mixed>>  $rows
     */
    private function collect(RemoteResponse $response, CarbonImmutable $from, CarbonImmutable $until, array &$rows): void
    {
        $dimensions = array_map(fn (mixed $header): string => (string) data_get($header, 'name'), (array) $response->get('dimensionHeaders', []));
        $metrics = array_map(fn (mixed $header): string => (string) data_get($header, 'name'), (array) $response->get('metricHeaders', []));

        foreach ((array) $response->get('rows', []) as $row) {
            $values = [];

            foreach ($dimensions as $index => $name) {
                $values[$name] = (string) data_get($row, "dimensionValues.{$index}.value", '');
            }

            if (preg_match('/^(\d{4})(\d{2})(\d{2})$/', $values['date'] ?? '', $date) !== 1) {
                continue;
            }

            $day = $date[1].'-'.$date[2].'-'.$date[3];

            if ($day < $from->toDateString() || $day > $until->toDateString()) {
                continue;
            }

            $record = [
                'date' => $day,
                'channel_group' => $this->text($values['sessionDefaultChannelGroup'] ?? '', 60),
                'source' => $this->text($values['sessionSource'] ?? '', 191),
                'medium' => $this->text($values['sessionMedium'] ?? '', 100),
            ];
            $key = $record['date']."\n".GoogleAnalyticsDay::hashOf($record['channel_group'], $record['source'], $record['medium']);
            $rows[$key] ??= $record + ['dimensions_hash' => GoogleAnalyticsDay::hashOf($record['channel_group'], $record['source'], $record['medium'])] + array_fill_keys(array_values(self::Metrics), 0);

            foreach ($metrics as $index => $name) {
                $column = self::Metrics[$name] ?? null;
                $value = data_get($row, "metricValues.{$index}.value");

                if ($column !== null && is_numeric($value)) {
                    $rows[$key][$column] += $column === 'key_events' ? round((float) $value, 2) : (int) round((float) $value);
                }
            }
        }
    }

    private function text(string $value, int $length): string
    {
        $value = trim($value);

        return $value === '' ? '(not set)' : Str::limit($value, $length, '');
    }

    private function describe(RemoteResponse $response, string $propertyId, GoogleConnection $connection): string
    {
        return match (true) {
            $response->status === 403 => 'The Google account '.$connection->label().' cannot read GA4 property '.$propertyId.' ('.GoogleApi::reason($response).'). Give it at least Viewer access in Google Analytics → Admin → Property access management.',
            $response->status === 404 => 'Google Analytics has no property '.$propertyId.' ('.GoogleApi::reason($response).').',
            GoogleApi::isTemporary($response) => 'Google Analytics could not answer now ('.($response->status ?? 'no answer').': '.GoogleApi::reason($response).'). It is tried again on the next import.',
            default => 'Google Analytics refused the report ('.$response->status.': '.GoogleApi::reason($response).').',
        };
    }

    private function failed(Website $website, string $reason): null
    {
        $website->forceFill(['ga4_last_error' => Str::limit($reason, 500, '')])->save();
        $this->alerts->raise(
            $this->alertKey($website),
            AlertSeverity::Warning,
            'Google Analytics figures were not imported',
            $website->name.': '.$reason,
            Integration::Google,
            ['website' => $website->getKey()],
        );

        return null;
    }

    private function alertKey(Website $website): string
    {
        return 'google.analytics.'.$website->getKey();
    }
}

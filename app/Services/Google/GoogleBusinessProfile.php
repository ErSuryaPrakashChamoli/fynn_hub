<?php

namespace App\Services\Google;

use App\Models\GoogleConnection;
use App\Services\Outbound\RemoteResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * The Google Business Profile locations a connected Google account
 * manages, read through the Account Management and Business Information
 * APIs, and whether FLI can use one. A location is kept as
 * "accounts/{account}/locations/{location}", the name the reviews and
 * posts methods (API v4) take.
 */
class GoogleBusinessProfile
{
    /**
     * Pages of 20 Business Profile accounts read, and of 100 locations
     * per account.
     */
    private const int MaxPages = 5;

    public function __construct(private GoogleApi $api) {}

    /**
     * The locations the account manages, by name, with their title and
     * town, or why they could not be listed.
     *
     * @return array{locations: array<string, string>, error: ?string}
     */
    public function locations(GoogleConnection $connection): array
    {
        try {
            $accounts = $this->pages($connection, 'gbp_accounts', $this->url('business_accounts_url', 'accounts'), ['pageSize' => 20], 'accounts');

            if ($accounts instanceof RemoteResponse) {
                return ['locations' => [], 'error' => 'Google Business Profile did not list the accounts: '.GoogleApi::reason($accounts)];
            }

            $locations = [];
            $seen = [];

            foreach ($accounts as $account) {
                $accountName = (string) data_get($account, 'name', '');

                if (preg_match('#^accounts/\d{1,30}$#', $accountName) !== 1) {
                    continue;
                }

                $listed = $this->pages($connection, 'gbp_locations', $this->url('business_information_url', $accountName.'/locations'), ['pageSize' => 100, 'readMask' => 'name,title,storefrontAddress'], 'locations');

                if ($listed instanceof RemoteResponse) {
                    return ['locations' => [], 'error' => 'Google Business Profile did not list the locations of '.Str::limit((string) data_get($account, 'accountName', $accountName), 100).': '.GoogleApi::reason($listed)];
                }

                foreach ($listed as $location) {
                    $locationId = Str::after((string) data_get($location, 'name', ''), 'locations/');
                    $name = $accountName.'/locations/'.$locationId;

                    if (! self::isLocation($name) || isset($seen[$locationId])) {
                        continue;
                    }

                    $seen[$locationId] = true;
                    $town = data_get($location, 'storefrontAddress.locality');
                    $locations[$name] = Str::limit(trim((string) data_get($location, 'title', '')) ?: $name, 120).(is_string($town) && trim($town) !== '' ? ', '.Str::limit(trim($town), 60) : '');
                }
            }
        } catch (GoogleOAuthException $exception) {
            return ['locations' => [], 'error' => $exception->getMessage()];
        }

        asort($locations, SORT_NATURAL | SORT_FLAG_CASE);

        return ['locations' => $locations, 'error' => null];
    }

    /**
     * The locations as listed in the last five minutes, for forms that ask
     * again on every change.
     *
     * @return array{locations: array<string, string>, error: ?string}
     */
    public function cachedLocations(GoogleConnection $connection): array
    {
        $key = 'google.business-locations.'.$connection->getKey();
        $cached = Cache::get($key);

        if (is_array($cached)) {
            return ['locations' => $cached, 'error' => null];
        }

        $answer = $this->locations($connection);

        if ($answer['error'] === null) {
            Cache::put($key, $answer['locations'], 300);
        }

        return $answer;
    }

    /**
     * The locations of the Google account chosen in a form, as listed in
     * the last five minutes, or why they could not be listed; none for an
     * account that cannot be used for Business Profile. Asked once per
     * request, however often the form asks.
     *
     * @return array{locations: array<string, string>, error: ?string}
     */
    public static function forForm(mixed $connectionId): array
    {
        $connectionId = (int) $connectionId;

        return once(function () use ($connectionId): array {
            $connection = $connectionId === 0 ? null : GoogleConnection::query()->find($connectionId);

            return $connection instanceof GoogleConnection && $connection->isUsable(GoogleConnection::BusinessProfileScope)
                ? app(self::class)->cachedLocations($connection)
                : ['locations' => [], 'error' => null];
        });
    }

    /**
     * Whether a value is a location as the reviews and posts methods name
     * it: "accounts/{account}/locations/{location}".
     */
    public static function isLocation(string $value): bool
    {
        return preg_match('#^accounts/\d{1,30}/locations/\d{1,30}$#', $value) === 1;
    }

    /**
     * Null when the account can read the location's reviews, else why not.
     */
    public function check(GoogleConnection $connection, string $location): ?string
    {
        try {
            $response = $this->api->get($connection, GoogleConnection::BusinessProfileScope, 'gbp_check', $this->url('business_profile_url', $location.'/reviews'), ['pageSize' => 1]);
        } catch (GoogleOAuthException $exception) {
            return $exception->getMessage();
        }

        return match (true) {
            $response->successful() => null,
            GoogleApi::isTemporary($response) => 'Google Business Profile could not answer now ('.($response->status ?? 'no answer').': '.GoogleApi::reason($response).'). Try again in a few minutes.',
            default => $this->describe($response, $location, $connection),
        };
    }

    /**
     * Why Google refused a request about a location, in words.
     */
    public function describe(RemoteResponse $response, string $location, GoogleConnection $connection): string
    {
        return match (true) {
            $response->status === 401 => 'Google did not accept FLI\'s access for '.$connection->label().' ('.GoogleApi::reason($response).'). It is renewed on the next try.',
            $response->status === 403 => 'The Google account '.$connection->label().' cannot manage the Business Profile location '.$location.' ('.GoogleApi::reason($response).'). Make it a manager of the profile in Google Business Profile; Google must also have approved FLI\'s access to the Business Profile APIs.',
            $response->status === 404 => 'Google Business Profile has no location '.$location.' that this account can see ('.GoogleApi::reason($response).').',
            GoogleApi::isTemporary($response) => 'Google Business Profile could not answer now ('.($response->status ?? 'no answer').': '.GoogleApi::reason($response).'). It is tried again on the next import.',
            default => 'Google Business Profile refused the request ('.$response->status.': '.GoogleApi::reason($response).'). Only verified locations can be used.',
        };
    }

    /**
     * The address of a Business Profile API method.
     */
    public function url(string $api, string $path): string
    {
        return rtrim((string) config('fynnhub.google.'.$api), '/').'/'.ltrim($path, '/');
    }

    /**
     * Every item of a paged list, or the answer that refused it.
     *
     * @param  array<string, scalar>  $query
     * @return list<mixed>|RemoteResponse
     *
     * @throws GoogleOAuthException
     */
    private function pages(GoogleConnection $connection, string $operation, string $url, array $query, string $field): array|RemoteResponse
    {
        $items = [];
        $token = null;

        for ($page = 0; $page < self::MaxPages; $page++) {
            $response = $this->api->get($connection, GoogleConnection::BusinessProfileScope, $operation, $url, $query + array_filter(['pageToken' => $token]));

            if (! $response->successful()) {
                return $response;
            }

            array_push($items, ...array_values((array) $response->get($field, [])));
            $token = $response->get('nextPageToken');

            if (! is_string($token) || $token === '') {
                break;
            }
        }

        return $items;
    }
}

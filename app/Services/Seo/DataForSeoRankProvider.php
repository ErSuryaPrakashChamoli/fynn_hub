<?php

namespace App\Services\Seo;

use App\Enums\Integration;
use App\Enums\SeoDevice;
use App\Services\Monitoring\HttpCallLogger;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * DataForSEO's Google Organic SERP API (v3, standard queue): checks are
 * posted up to 100 at a time and each result is read back by its task ID,
 * free for 30 days after posting. FLI's account signs in with HTTP Basic
 * authentication (the API login and API password from DataForSEO's API
 * Access page). Each check posted is charged to that account.
 */
class DataForSeoRankProvider implements RankProvider
{
    private const int TasksPerPost = 100;

    private const int Created = 20100;

    private const int Ok = 20000;

    /**
     * Task status codes of a check still being run: "task handed" and
     * "task in queue".
     *
     * @var list<int>
     */
    private const array Waiting = [40601, 40602];

    private const int NoResults = 40102;

    public function __construct(private HttpCallLogger $logger) {}

    public function source(): string
    {
        return 'dataforseo';
    }

    public function submit(array $checks): array
    {
        $answers = [];

        foreach (array_chunk($checks, self::TasksPerPost, true) as $chunk) {
            $references = array_map('strval', array_keys($chunk));
            $tasks = [];

            foreach ($chunk as $reference => $check) {
                $tasks[] = [
                    'keyword' => $check['keyword'],
                    'location_name' => $check['location'],
                    'language_code' => $check['language'],
                    'device' => $check['device'] === SeoDevice::Mobile ? 'mobile' : 'desktop',
                    'depth' => (int) config('fynnhub.seo.rank_depth'),
                    'tag' => (string) $reference,
                ];
            }

            $json = $this->call('rank_task_post', 'POST', '/serp/google/organic/task_post', $tasks);

            foreach (array_values((array) ($json['tasks'] ?? [])) as $index => $task) {
                $reference = (string) (data_get($task, 'data.tag') ?? ($references[$index] ?? ''));

                if (! in_array($reference, $references, true)) {
                    continue;
                }

                $id = data_get($task, 'id');
                $answers[$reference] = (int) data_get($task, 'status_code') === self::Created && is_string($id) && $id !== ''
                    ? ['task_id' => $id, 'error' => null]
                    : ['task_id' => null, 'error' => 'DataForSEO did not take the check ('.self::status($task).').'];
            }

            foreach ($references as $reference) {
                $answers[$reference] ??= ['task_id' => null, 'error' => 'DataForSEO did not say whether it took the check.'];
            }
        }

        return $answers;
    }

    public function result(string $taskId): RankResult
    {
        $json = $this->call('rank_task_get', 'GET', '/serp/google/organic/task_get/regular/'.rawurlencode($taskId));
        $task = data_get($json, 'tasks.0');
        $code = (int) data_get($task, 'status_code');

        if (in_array($code, self::Waiting, true)) {
            return RankResult::waiting();
        }

        if ($code === self::NoResults) {
            return RankResult::ready([], null);
        }

        if ($code !== self::Ok) {
            return RankResult::failed('DataForSEO could not check it ('.self::status($task).').');
        }

        $result = data_get($task, 'result.0');
        $organic = [];

        foreach ((array) data_get($result, 'items', []) as $item) {
            $position = data_get($item, 'rank_group');

            if (data_get($item, 'type') !== 'organic' || ! is_string(data_get($item, 'domain')) || ! is_numeric($position)) {
                continue;
            }

            $url = data_get($item, 'url');
            $organic[] = ['domain' => (string) data_get($item, 'domain'), 'url' => is_string($url) && $url !== '' ? mb_substr($url, 0, 500) : null, 'position' => (int) $position];
        }

        usort($organic, fn (array $first, array $second): int => $first['position'] <=> $second['position']);

        return RankResult::ready($organic, self::time(data_get($result, 'datetime')));
    }

    /**
     * @param  list<array<string, mixed>>|null  $body
     * @return array<string, mixed>
     *
     * @throws RankProviderException
     */
    private function call(string $operation, string $method, string $path, ?array $body = null): array
    {
        $url = rtrim((string) config('fynnhub.seo.dataforseo.url'), '/').$path;
        $started = hrtime(true);

        try {
            $request = Http::withBasicAuth((string) config('fynnhub.seo.dataforseo.login'), (string) config('fynnhub.seo.dataforseo.password'))
                ->acceptJson()
                ->timeout((int) config('fynnhub.seo.dataforseo.timeout_seconds'))
                ->connectTimeout(10)
                ->withUserAgent('FynnHub/1.0');
            $response = $method === 'GET' ? $request->get($url) : $request->post($url, $body ?? []);
        } catch (ConnectionException $exception) {
            $error = 'DataForSEO could not be reached ('.Str::limit($exception->getMessage(), 200).'). It is tried again on the next run.';
            $this->logger->record(Integration::SeoData, $operation, $method, $url, null, $this->elapsed($started), false, $error);

            throw new RankProviderException($error);
        }

        $json = $response->json();
        $json = is_array($json) ? $json : [];
        $problem = $response->successful() && (int) ($json['status_code'] ?? 0) === self::Ok ? null : $this->problem($response, $json);
        $this->logger->record(Integration::SeoData, $operation, $method, $url, $response->status(), $this->elapsed($started), $problem === null, $problem);

        if ($problem !== null) {
            throw new RankProviderException($problem);
        }

        return $json;
    }

    /**
     * @param  array<string, mixed>  $json
     */
    private function problem(Response $response, array $json): string
    {
        $code = (int) ($json['status_code'] ?? 0);
        $status = ($code ?: $response->status()).': '.Str::limit((string) ($json['status_message'] ?? 'no message'), 200);

        return match (true) {
            $code === 40100 || $response->status() === 401 => "DataForSEO refused FLI's sign-in ({$status}). Check FLI_DATAFORSEO_LOGIN and FLI_DATAFORSEO_PASSWORD: the API login and API password from DataForSEO's API Access page.",
            in_array($code, [40200, 40210], true) || $response->status() === 402 => "DataForSEO's account for FLI has no funds left ({$status}). Add funds there; positions still come from imports meanwhile.",
            $code === 40203 => "DataForSEO's account for FLI has reached its spending limit ({$status}). Raise the limit there; positions still come from imports meanwhile.",
            in_array($code, [40202, 40209], true) || $response->status() === 429 || $code >= 50000 || $response->status() >= 500 => "DataForSEO could not answer now ({$status}). It is tried again on the next run.",
            default => "DataForSEO refused the request ({$status}).",
        };
    }

    private static function status(mixed $task): string
    {
        return (int) data_get($task, 'status_code').': '.Str::limit((string) data_get($task, 'status_message', 'no message'), 200);
    }

    private static function time(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->utc();
        } catch (Throwable) {
            return null;
        }
    }

    private function elapsed(int $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }
}

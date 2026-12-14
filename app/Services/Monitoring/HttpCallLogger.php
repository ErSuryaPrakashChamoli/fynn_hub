<?php

namespace App\Services\Monitoring;

use App\Enums\Integration;
use App\Models\HttpCallLog;
use Illuminate\Support\Str;
use Throwable;

/**
 * Records the metadata of outbound HTTP calls for monitoring. Query values
 * that carry credentials are removed from the stored URL.
 */
class HttpCallLogger
{
    /**
     * @var list<string>
     */
    private const array SecretParameters = ['access_token', 'appsecret_proof', 'input_token', 'client_secret', 'fb_exchange_token'];

    public function record(Integration $integration, string $operation, string $method, string $url, ?int $status, int $durationMs, bool $successful, ?string $error = null): void
    {
        try {
            HttpCallLog::query()->create([
                'integration' => $integration,
                'operation' => $operation,
                'method' => $method,
                'url' => self::redactUrl($url),
                'status_code' => $status,
                'duration_ms' => $durationMs,
                'successful' => $successful,
                'error' => $error === null ? null : Str::limit($error, 1000),
            ]);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    public static function redactUrl(string $url): string
    {
        $parts = parse_url($url);

        if (! isset($parts['query'])) {
            return $url;
        }

        parse_str($parts['query'], $query);

        foreach (self::SecretParameters as $parameter) {
            if (array_key_exists($parameter, $query)) {
                $query[$parameter] = 'REDACTED';
            }
        }

        return Str::before($url, '?').'?'.http_build_query($query);
    }
}

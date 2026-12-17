<?php

namespace App\Services\Monitoring;

use App\Enums\Integration;
use App\Models\HttpCallLog;
use Illuminate\Support\Str;
use Throwable;

/**
 * Records the metadata of outbound HTTP calls for monitoring. Query values
 * that carry credentials or signed media links are removed from the stored
 * URL, and post text is shortened.
 */
class HttpCallLogger
{
    /**
     * @var list<string>
     */
    private const array SecretParameters = ['access_token', 'appsecret_proof', 'input_token', 'client_secret', 'fb_exchange_token', 'api_secret', 'url', 'image_url', 'video_url'];

    /**
     * @var list<string>
     */
    private const array TextParameters = ['message', 'caption'];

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

        foreach (self::TextParameters as $parameter) {
            if (is_string($query[$parameter] ?? null)) {
                $query[$parameter] = Str::limit($query[$parameter], 100);
            }
        }

        return Str::before($url, '?').'?'.http_build_query($query);
    }
}

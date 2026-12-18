<?php

namespace App\Services\Microsoft;

use App\Enums\Integration;
use App\Models\AdPlatformConnection;
use App\Services\Ads\AdPlatformException;
use App\Services\Monitoring\HttpCallLogger;
use App\Services\Outbound\RemoteResponse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Calls to Microsoft Advertising's REST services (Customer Management and
 * Reporting, v13) as a connected user, with FLI's developer token, each
 * logged. Microsoft reports failures in an `ApplicationFault` envelope
 * holding operation errors with a numeric code, a symbolic code and a
 * message; an expired or refused sign-in makes the next call renew the
 * access token.
 */
class MicrosoftAdsApi
{
    /**
     * Microsoft Advertising's codes for a sign-in it does not accept:
     * InvalidCredentials and AuthenticationTokenExpired.
     */
    public const array SignInCodes = [105, 109];

    /**
     * Bytes of a downloaded report FLI accepts at most.
     */
    private const int MaxDownloadBytes = 20_000_000;

    public function __construct(
        private MicrosoftAdsOAuth $oauth,
        private HttpCallLogger $logger,
    ) {}

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers  such as CustomerId and CustomerAccountId
     *
     * @throws AdPlatformException when the user's access cannot be used
     */
    public function post(AdPlatformConnection $connection, string $operation, string $url, array $body, array $headers = []): RemoteResponse
    {
        $result = self::send($this->logger, $this->oauth->accessToken($connection), $operation, $url, $body, $headers);

        if ($result->status === 401 || in_array(self::fault($result)['code'], self::SignInCodes, true)) {
            $connection->forceFill(['access_token_expires_at' => null])->save();
        }

        return $result;
    }

    /**
     * The report file at the address Microsoft gave, which needs no
     * sign-in and works for a few minutes. Null when it could not be read.
     */
    public function download(string $url): ?string
    {
        $started = hrtime(true);

        if (parse_url($url, PHP_URL_SCHEME) !== 'https') {
            $this->logger->record(Integration::Microsoft, 'microsoft_report_download', 'GET', 'not https', null, 0, false, 'Not an https address');

            return null;
        }

        try {
            $response = Http::timeout(120)->connectTimeout(10)->get($url);
            $body = $response->successful() ? $response->body() : null;
            $error = match (true) {
                ! $response->successful() => 'Microsoft answered '.$response->status().'.',
                strlen((string) $body) > self::MaxDownloadBytes => 'The report is larger than FLI reads.',
                default => null,
            };
            $status = $response->status();
        } catch (ConnectionException $exception) {
            [$body, $status, $error] = [null, null, 'Could not reach Microsoft: '.Str::limit($exception->getMessage(), 300)];
        }

        $this->logger->record(Integration::Microsoft, 'microsoft_report_download', 'GET', (string) strtok($url, '?'), $status, self::elapsed($started), $error === null, $error);

        return $error === null ? $body : null;
    }

    /**
     * One logged POST with the user's access token and the developer
     * token.
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers
     */
    public static function send(HttpCallLogger $logger, string $token, string $operation, string $url, array $body, array $headers = []): RemoteResponse
    {
        $started = hrtime(true);

        try {
            $response = Http::withToken($token)
                ->withHeaders(['DeveloperToken' => (string) config('fynnhub.microsoft_ads.developer_token'), ...$headers])
                ->asJson()->acceptJson()
                ->timeout((int) config('fynnhub.microsoft_ads.timeout'))->connectTimeout(5)
                ->post($url, $body);
            $json = $response->json();
            $result = new RemoteResponse($response->status(), is_array($json) ? $json : null, self::elapsed($started), $response->successful() ? null : 'Microsoft Advertising answered '.$response->status().'.');
        } catch (ConnectionException $exception) {
            $result = new RemoteResponse(null, null, self::elapsed($started), 'Could not reach Microsoft Advertising: '.Str::limit($exception->getMessage(), 300));
        }

        $logger->record(Integration::Microsoft, $operation, 'POST', $url, $result->status, $result->durationMs, $result->successful(), $result->error);

        return $result;
    }

    /**
     * A service's address of an operation, such as `User/Query`.
     *
     * @param  'customer_url'|'reporting_url'  $service
     */
    public static function url(string $service, string $path): string
    {
        return rtrim((string) config('fynnhub.microsoft_ads.'.$service), '/').'/'.ltrim($path, '/');
    }

    /**
     * The first error Microsoft Advertising reported: its numeric code,
     * symbolic code and message, from the `ApplicationFault` envelope or
     * from the error lists at the top level.
     *
     * @return array{code: ?int, name: ?string, message: ?string}
     */
    public static function fault(RemoteResponse $response): array
    {
        foreach (['ApplicationFault.OperationErrors', 'ApplicationFault.Errors', 'ApplicationFault.BatchErrors', 'OperationErrors', 'Errors', 'BatchErrors'] as $path) {
            $error = $response->get($path.'.0');

            if (is_array($error)) {
                $code = $error['Code'] ?? null;
                $name = $error['ErrorCode'] ?? null;
                $message = $error['Message'] ?? null;

                return [
                    'code' => is_numeric($code) ? (int) $code : null,
                    'name' => is_string($name) && $name !== '' ? $name : null,
                    'message' => is_string($message) && $message !== '' ? $message : null,
                ];
            }
        }

        return ['code' => null, 'name' => null, 'message' => null];
    }

    /**
     * What went wrong, as Microsoft Advertising said it: "105
     * InvalidCredentials: message", or the answer's status.
     */
    public static function describe(RemoteResponse $response): string
    {
        $fault = self::fault($response);
        $label = trim(implode(' ', array_filter([$fault['code'] === null ? null : (string) $fault['code'], $fault['name']], fn (?string $part): bool => $part !== null)));
        $text = match (true) {
            $label !== '' && $fault['message'] !== null => $label.': '.$fault['message'],
            $label !== '' => $label,
            $fault['message'] !== null => $fault['message'],
            default => (string) ($response->error ?? 'no reason given'),
        };

        return Str::limit($text, 300);
    }

    public static function elapsed(int $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }
}

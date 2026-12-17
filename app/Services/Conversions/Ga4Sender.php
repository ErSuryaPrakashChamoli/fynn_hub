<?php

namespace App\Services\Conversions;

use App\Enums\Integration;
use App\Models\ConversionDestination;
use App\Services\Monitoring\HttpCallLogger;
use App\Services\Outbound\RemoteResponse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Reports a stage to a GA4 property through the Measurement Protocol, as
 * an event of the visitor the website's Google tag knew (its client ID),
 * with hashed contact details and consent for measurement only (ad user
 * data granted, ad personalisation denied).
 *
 * GA4 answers 2xx to every request it receives, even one it then ignores,
 * so a 2xx is recorded as sent, not as counted. Anything else is not
 * retried except a busy or unreachable server.
 */
class Ga4Sender implements ConversionSender
{
    public function __construct(private HttpCallLogger $logger) {}

    public function send(ConversionEvent $event): ConversionAnswer
    {
        $clientId = $event->clickIds['ga_client_id'] ?? null;

        if ($clientId === null) {
            return ConversionAnswer::rejected('Not sent: no Google Analytics client ID came with this lead.');
        }

        $response = $this->post($event->destination, self::body($event, $clientId), 'ga4_collect');

        return match (true) {
            $response->successful() => ConversionAnswer::delivered($response),
            $response->status === null, $response->status === 429, $response->status >= 500 => ConversionAnswer::retry($response, (string) $response->error),
            default => ConversionAnswer::failed($response, (string) $response->error),
        };
    }

    /**
     * The Measurement Protocol body for one event.
     *
     * @return array<string, mixed>
     */
    public static function body(ConversionEvent $event, string $clientId): array
    {
        $occurredAt = $event->occurredAt->isFuture() ? now()->toImmutable() : $event->occurredAt;
        $params = array_filter([
            'lead_source' => $event->leadSource,
            'currency' => $event->value === null ? null : $event->currency,
            'value' => $event->value,
        ], fn (mixed $value): bool => $value !== null);
        $userData = array_filter([
            'sha256_email_address' => $event->email === null ? null : [HashedIdentity::googleAnalyticsEmail($event->email)],
            'sha256_phone_number' => $event->mobile === null ? null : [HashedIdentity::googlePhone($event->mobile)],
        ]);

        return array_filter([
            'client_id' => $clientId,
            'timestamp_micros' => $occurredAt->getTimestamp() * 1_000_000,
            'consent' => ['ad_user_data' => 'GRANTED', 'ad_personalization' => 'DENIED'],
            'user_data' => $userData,
            'events' => [array_filter(['name' => $event->eventName, 'params' => $params])],
        ], fn (mixed $value): bool => $value !== []);
    }

    /**
     * Asks GA4's validation server about a body: the messages it gives, an
     * empty list when it finds nothing wrong, or the error text when it
     * could not be asked. It does not check the API secret.
     *
     * @param  array<string, mixed>  $body
     * @return list<string>|string
     */
    public function validate(ConversionDestination $destination, array $body): array|string
    {
        $response = $this->post($destination, $body, 'ga4_validate');

        if (! $response->successful()) {
            return (string) $response->error;
        }

        return array_values(array_map(
            fn (mixed $message): string => Str::limit((string) data_get($message, 'description', 'Not valid.'), 200),
            (array) $response->get('validationMessages', []),
        ));
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function post(ConversionDestination $destination, array $body, string $operation): RemoteResponse
    {
        $url = (string) config($operation === 'ga4_validate' ? 'fynnhub.conversions.ga4_debug_url' : 'fynnhub.conversions.ga4_url');
        $query = ['measurement_id' => $destination->account_id, 'api_secret' => (string) $destination->secret];
        $started = hrtime(true);

        try {
            $response = Http::timeout((int) config('fynnhub.conversions.timeout'))->connectTimeout(5)->acceptJson()->withUserAgent('FynnHub/1.0')
                ->withQueryParameters($query)
                ->post($url, $body);
            $json = $response->json();

            $result = new RemoteResponse(
                $response->status(),
                is_array($json) ? $json : null,
                $this->elapsed($started),
                $response->successful() ? null : 'Google Analytics answered '.$response->status().'.',
            );
        } catch (ConnectionException $exception) {
            $result = new RemoteResponse(null, null, $this->elapsed($started), 'Could not reach Google Analytics: '.Str::limit($exception->getMessage(), 300));
        }

        $this->logger->record(Integration::Google, $operation, 'POST', $url.'?'.http_build_query($query), $result->status, $result->durationMs, $result->successful(), $result->error);

        return $result;
    }

    private function elapsed(int $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }
}

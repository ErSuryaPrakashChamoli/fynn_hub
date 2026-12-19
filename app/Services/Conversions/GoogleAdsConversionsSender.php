<?php

namespace App\Services\Conversions;

use App\Enums\Integration;
use App\Models\GoogleConnection;
use App\Services\Google\GoogleOAuth;
use App\Services\Google\GoogleOAuthException;
use App\Services\Monitoring\HttpCallLogger;
use App\Services\Outbound\RemoteResponse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Sends one stage to Google Ads as an offline conversion through Google's
 * Data Manager API (`events:ingest`), which Google requires for new
 * offline-conversion integrations. The stage's conversion action must be
 * of the "Import from clicks" kind. The lead's Google click ID is sent when
 * there is one, and the person's email and mobile, hashed as Google
 * documents, so leads without a click ID can still be matched. Google
 * answers with a request ID and processes the events later; a 2xx means
 * taken, not yet accepted (see GoogleAdsConversionResults).
 */
class GoogleAdsConversionsSender implements ConversionSender
{
    public function __construct(
        private GoogleOAuth $oauth,
        private HttpCallLogger $logger,
    ) {}

    public function send(ConversionEvent $event, bool $validateOnly = false): ConversionAnswer
    {
        $destination = $event->destination;
        $body = self::body($event, $validateOnly);

        if (! isset($body['events'][0]['adIdentifiers']) && ! isset($body['events'][0]['userData'])) {
            return ConversionAnswer::rejected('Not sent: Google Ads needs a Google click ID or the person\'s email or mobile.');
        }

        $connection = $destination->googleConnection;

        if (! $connection instanceof GoogleConnection) {
            return ConversionAnswer::failed(new RemoteResponse(null, error: 'No Google account'), 'Not sent: no Google account is chosen for '.$destination->label().'.');
        }

        try {
            $token = $this->oauth->accessToken($connection, GoogleConnection::DataManagerScope);
        } catch (GoogleOAuthException $exception) {
            $response = new RemoteResponse(null, error: $exception->getMessage());

            return $exception->temporary
                ? ConversionAnswer::retry($response, $exception->getMessage())
                : ConversionAnswer::failed($response, 'Not sent: '.$exception->getMessage());
        }

        $response = $this->post($token, $body, $validateOnly);
        $detail = $this->detail($response);

        if ($response->status === 401) {
            // The token was refused although it had not expired: get a new
            // one on the next attempt.
            $connection->forceFill(['access_token_expires_at' => null])->save();
        }

        return match (true) {
            $response->successful() => ConversionAnswer::delivered($response, $this->requestId($response)),
            $response->status === null, $response->status === 401, $response->status === 429, $response->status >= 500 => ConversionAnswer::retry($response, $response->status === null ? (string) $response->error : 'Google Ads did not take the conversion yet ('.$response->status.'): '.$detail),
            $response->status === 403 => ConversionAnswer::failed($response, 'Google refused access to '.$destination->label().' ('.$detail.'). The Google account '.$connection->label().' needs access to it, or a manager account to sign in through.'),
            default => ConversionAnswer::rejected('Google Ads refused the conversion ('.$response->status.'): '.$detail, $response),
        };
    }

    /**
     * The `events:ingest` body for one conversion.
     *
     * @return array<string, mixed>
     */
    public static function body(ConversionEvent $event, bool $validateOnly = false): array
    {
        $destination = $event->destination;
        $occurredAt = $event->occurredAt->isFuture() ? now()->toImmutable() : $event->occurredAt;
        $clickIds = array_intersect_key($event->clickIds, array_flip(['gclid', 'gbraid', 'wbraid']));
        $identifiers = array_values(array_filter([
            $event->email === null ? null : ['emailAddress' => HashedIdentity::googleAdsEmail($event->email)],
            $event->mobile === null ? null : ['phoneNumber' => HashedIdentity::googlePhone($event->mobile)],
        ]));

        $conversion = array_filter([
            'transactionId' => $event->eventId,
            'eventTimestamp' => $occurredAt->utc()->format('Y-m-d\TH:i:s\Z'),
            'eventSource' => self::eventSource($event->leadSource),
            'adIdentifiers' => $clickIds === [] ? null : $clickIds,
            'userData' => $identifiers === [] ? null : ['userIdentifiers' => $identifiers],
            'conversionValue' => $event->value,
            'currency' => $event->value === null ? null : $event->currency,
        ], fn (mixed $value): bool => $value !== null);

        $target = array_filter([
            'operatingAccount' => ['accountType' => 'GOOGLE_ADS', 'accountId' => $destination->account_id],
            'loginAccount' => blank($destination->login_account_id) ? null : ['accountType' => 'GOOGLE_ADS', 'accountId' => $destination->login_account_id],
            'productDestinationId' => $event->eventName,
        ], fn (mixed $value): bool => $value !== null);

        return array_filter([
            'destinations' => [$target],
            'events' => [$conversion],
            'consent' => ['adUserData' => 'CONSENT_GRANTED', 'adPersonalization' => 'CONSENT_DENIED'],
            'encoding' => 'HEX',
            'validateOnly' => $validateOnly ? true : null,
        ], fn (mixed $value): bool => $value !== null);
    }

    /**
     * Where the lead came from, as Google's event sources name it.
     */
    public static function eventSource(?string $leadSource): string
    {
        return match ($leadSource) {
            'website', 'google_ads', 'facebook', 'instagram', 'partner_api' => 'WEB',
            'phone' => 'PHONE',
            'whatsapp', 'email' => 'MESSAGE',
            'walk_in' => 'IN_STORE',
            default => 'OTHER',
        };
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function post(string $token, array $body, bool $validateOnly): RemoteResponse
    {
        $url = rtrim((string) config('fynnhub.conversions.data_manager_url'), '/').'/events:ingest';
        $started = hrtime(true);

        try {
            $response = Http::withToken($token)->acceptJson()->timeout((int) config('fynnhub.conversions.timeout'))->connectTimeout(5)
                ->withUserAgent('FynnHub/1.0')
                ->post($url, $body);
            $json = $response->json();

            $result = new RemoteResponse(
                $response->status(),
                is_array($json) ? $json : null,
                (int) round((hrtime(true) - $started) / 1_000_000),
                $response->successful() ? null : 'Google answered '.$response->status().'.',
            );
        } catch (ConnectionException $exception) {
            $result = new RemoteResponse(null, null, (int) round((hrtime(true) - $started) / 1_000_000), 'Could not reach Google: '.Str::limit($exception->getMessage(), 300));
        }

        $this->logger->record(Integration::Google, $validateOnly ? 'datamanager_validate' : 'datamanager_ingest', 'POST', $url, $result->status, $result->durationMs, $result->successful(), $result->error);

        return $result;
    }

    /**
     * The ID the result is looked up with later: whole, or not at all.
     */
    private function requestId(RemoteResponse $response): ?string
    {
        $id = $response->get('requestId');

        return is_string($id) && $id !== '' && strlen($id) <= 191 ? $id : null;
    }

    /**
     * Google's reason: its message, and the first field it named.
     */
    private function detail(RemoteResponse $response): string
    {
        $message = $response->get('error.message');
        $violation = collect((array) $response->get('error.details', []))
            ->flatMap(fn (mixed $detail): array => (array) data_get($detail, 'fieldViolations', []))
            ->first();
        $field = is_array($violation) && is_string($violation['field'] ?? null)
            ? ' ('.$violation['field'].(is_string($violation['description'] ?? null) ? ': '.$violation['description'] : '').')'
            : '';

        return Str::limit((is_string($message) ? $message : (string) ($response->error ?? 'no reason given')).$field, 300);
    }
}

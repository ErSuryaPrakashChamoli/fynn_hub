<?php

namespace App\Services\Conversions;

use App\Enums\AlertSeverity;
use App\Enums\ConversionPlatform;
use App\Enums\ConversionResult;
use App\Enums\DeliveryStatus;
use App\Enums\DeliveryTarget;
use App\Enums\Integration;
use App\Models\ConversionDestination;
use App\Models\GoogleConnection;
use App\Models\OutboundDelivery;
use App\Services\Google\GoogleOAuth;
use App\Services\Google\GoogleOAuthException;
use App\Services\Monitoring\AlertManager;
use App\Services\Monitoring\HttpCallLogger;
use App\Services\Outbound\RemoteResponse;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Finds out what became of the conversions Google Ads took. Google answers
 * a conversion at once with a request ID and processes it later, for up to
 * 24 hours; `requestStatus:retrieve` then says whether it was recorded.
 * FLI asks on the timetable Google recommends: after 30 minutes, then ever
 * less often, at most an hour apart, for 24 hours. Only Google's own
 * "success" counts as accepted: when it has not said by then, the result is
 * kept as not known, with the reason.
 */
class GoogleAdsConversionResults
{
    private const int FirstCheckMinutes = 30;

    private const float Backoff = 1.3;

    private const int LongestWaitMinutes = 60;

    private const int GiveUpAfterHours = 24;

    /**
     * Conversions asked about per destination in one round.
     */
    private const int RoundSize = 100;

    /**
     * How many of a destination's latest results decide whether something
     * is wrong with all of them, and whether it is over.
     */
    private const int LatestResults = 5;

    /**
     * Reasons that lie in the client's Google Ads account or conversion
     * action, so other conversions will be refused too until it is changed.
     *
     * @var list<string>
     */
    private const array SetupReasons = [
        'DESTINATION_ACCOUNT_ENHANCED_CONVERSIONS_TERMS_NOT_SIGNED',
        'DESTINATION_TOO_RECENTLY_CREATED',
        'EXTERNAL_ATTRIBUTION_DATA_MISSING',
        'NO_CONSENT',
        'ONE_PER_CLICK_CONVERSION_ACTION_NOT_PERMITTED_WITH_BRAID',
    ];

    /**
     * Google's reasons (without their prefix) in plain words. Google may add
     * others; those are shown as Google names them.
     *
     * @var array<string, string>
     */
    private const array Reasons = [
        'CLICK_NOT_FOUND' => 'no ad click matches the details sent',
        'CONVERSION_PRECEDES_CLICK' => 'the stage is dated before the ad click',
        'DENIED_CONSENT' => 'the person, or the default set in the Google Ads account, does not allow their data to be used for ads',
        'DESTINATION_ACCOUNT_ENHANCED_CONVERSIONS_TERMS_NOT_SIGNED' => 'the terms for enhanced conversions have not been accepted in the Google Ads account',
        'DESTINATION_TOO_RECENTLY_CREATED' => 'the conversion action was created too recently; send it again in a few hours',
        'DUPLICATE_GCLID' => 'Google already has a conversion for this ad click at this time',
        'EVENT_TOO_OLD' => 'the stage was reached longer ago than Google takes',
        'EXPIRED_CLICK' => 'the ad click is older than the conversion action counts',
        'EXTERNAL_ATTRIBUTION_DATA_MISSING' => 'the conversion action uses external attribution, which FLI does not send; choose an "Import from clicks" action',
        'INTERNAL_ERROR' => 'an error inside Google; send it again',
        'INVALID_AD_IDENTIFIERS' => 'Google could not use the click ID',
        'INVALID_CLICK' => 'the click ID does not come from a Google Ads ad',
        'INVALID_EVENT' => 'Google calls the conversion invalid',
        'INVALID_FORMAT' => 'Google calls the conversion wrongly formatted',
        'INVALID_GBRAID' => 'the Google click ID (gbraid) could not be read',
        'INVALID_GCLID' => 'the Google click ID (gclid) could not be read',
        'INVALID_OPERATING_ACCOUNT_FOR_CLICK' => 'the ad click belongs to another Google Ads account',
        'INVALID_WBRAID' => 'the Google click ID (wbraid) could not be read',
        'NO_CONSENT' => 'Google is missing consent that the Google Ads account itself has to give',
        'ONE_PER_CLICK_CONVERSION_ACTION_NOT_PERMITTED_WITH_BRAID' => 'the conversion action counts one conversion per click, which Google does not allow for clicks from iOS (gbraid, wbraid); set it to count every conversion',
        'OPERATING_ACCOUNT_MISMATCH_FOR_AD_IDENTIFIER' => 'the ad click belongs to another Google Ads account',
        'TOO_RECENT_CLICK' => 'the ad click was too recent; send it again in a few hours',
        'UNKNOWN_CONSENT' => 'Google could not tell whether the person agreed to ad measurement',
        'USER_ID_NOT_FOUND' => 'Google does not know the person from the email or mobile sent',
        'USER_ID_NOT_FOUND_FOR_GCLID' => 'Google does not know the person behind the click ID',
    ];

    public function __construct(
        private GoogleOAuth $oauth,
        private HttpCallLogger $logger,
        private AlertManager $alerts,
    ) {}

    /**
     * The result fields of a delivery once an attempt is over: a conversion
     * Google Ads took waits for its result, anything else has none.
     *
     * @return array<string, mixed>
     */
    public static function afterAttempt(DeliveryTarget $target, DeliveryStatus $outcome, ?string $requestId): array
    {
        $isTaken = $target === DeliveryTarget::GoogleAdsConversions && $outcome === DeliveryStatus::Delivered;

        return [
            'result' => match (true) {
                ! $isTaken => null,
                $requestId === null => ConversionResult::Unknown,
                default => ConversionResult::Waiting,
            },
            'result_detail' => $isTaken && $requestId === null ? 'Google took the conversion without naming a request ID, so its result cannot be looked up.' : null,
            'result_checks' => 0,
            'result_check_at' => $isTaken && $requestId !== null ? now()->addMinutes(self::FirstCheckMinutes) : null,
            'result_at' => null,
        ];
    }

    /**
     * Asks Google about every conversion whose next look is due. A
     * destination whose turn fails is reported and does not hold up the
     * others.
     *
     * @return array{accepted: int, refused: int, unknown: int, waiting: int, failed: int}
     */
    public function checkDue(): array
    {
        $counts = ['accepted' => 0, 'refused' => 0, 'unknown' => 0, 'waiting' => 0, 'failed' => 0];
        $organizationIds = $this->due()->distinct()->pluck('organization_id');

        foreach ($organizationIds as $organizationId) {
            TenantContext::run($organizationId, function () use (&$counts): void {
                ConversionDestination::query()
                    ->where('platform', ConversionPlatform::GoogleAds)
                    ->with('googleConnection')
                    ->orderBy('id')
                    ->get()
                    ->each(function (ConversionDestination $destination) use (&$counts): void {
                        try {
                            $this->checkDestination($destination, $counts);
                        } catch (Throwable $exception) {
                            report($exception);
                            $counts['failed']++;
                        }
                    });
            });
        }

        return $counts;
    }

    /**
     * @param  array{accepted: int, refused: int, unknown: int, waiting: int, failed: int}  $counts
     */
    private function checkDestination(ConversionDestination $destination, array &$counts): void
    {
        $deliveries = $this->due()
            ->where('idempotency_key', 'like', $destination->deliveryKeyPrefix().'%')
            ->orderBy('result_check_at')
            ->orderBy('id')
            ->limit(self::RoundSize)
            ->get();

        foreach ($deliveries as $delivery) {
            $isGoogleAnswering = $this->check($delivery, $destination);
            $counts[$delivery->result->value]++;

            if (! $isGoogleAnswering) {
                // The rest would fare the same; they stay due for the next round.
                return;
            }
        }
    }

    /**
     * @return Builder<OutboundDelivery>
     */
    private function due(): Builder
    {
        return OutboundDelivery::query()->where('result_check_at', '<=', now());
    }

    /**
     * Looks one conversion up. Anything but a definite answer (an account
     * that lost its access, an error, "still processing") is asked about
     * again later, as someone may put it right. False when Google itself is
     * out of reach or refuses the sign-in.
     */
    private function check(OutboundDelivery $delivery, ConversionDestination $destination): bool
    {
        $connection = $destination->googleConnection;

        if (! $connection instanceof GoogleConnection) {
            $this->askAgainLater($delivery, 'No Google account is chosen for '.$destination->label().'.');

            return true;
        }

        try {
            $token = $this->oauth->accessToken($connection, GoogleConnection::DataManagerScope);
        } catch (GoogleOAuthException $exception) {
            $this->askAgainLater($delivery, $exception->getMessage());

            return ! $exception->temporary;
        }

        $response = $this->retrieve($token, (string) $delivery->remote_id);

        if ($response->status === 401) {
            $connection->forceFill(['access_token_expires_at' => null])->save();
        }

        if (! $response->successful()) {
            $message = $response->get('error.message');
            $this->askAgainLater($delivery, $response->error.(is_string($message) ? ' '.Str::limit($message, 300) : ''));

            return ! ($response->status === null || in_array($response->status, [401, 429], true) || $response->status >= 500);
        }

        $this->read($delivery, $destination, (array) $response->get('requestStatusPerDestination.0', []));

        return true;
    }

    /**
     * Google's answer for the one destination and one conversion FLI puts in
     * a request.
     *
     * @param  array<string, mixed>  $answer
     */
    private function read(OutboundDelivery $delivery, ConversionDestination $destination, array $answer): void
    {
        $errors = $this->reasons($answer, 'errorInfo.errorCounts');
        $warnings = $this->reasons($answer, 'warningInfo.warningCounts');

        match ($answer['requestStatus'] ?? null) {
            'SUCCESS' => $this->settle($delivery, $destination, ConversionResult::Accepted, $warnings === [] ? null : 'Accepted, but Google ignored part of it: '.$this->inWords($warnings).'.'),
            // FLI gives every conversion its own ID, so Google can only have
            // it already from an earlier attempt whose answer was lost.
            'FAILED' => in_array('DUPLICATE_TRANSACTION_ID', $errors, true)
                ? $this->settle($delivery, $destination, ConversionResult::Accepted, 'Google already had this conversion from an earlier attempt.')
                : $this->settle($delivery, $destination, ConversionResult::Refused, $errors === [] ? 'Google refused it without saying why.' : 'Google refused it: '.$this->inWords($errors).'.', $errors),
            'PARTIAL_SUCCESS' => $this->settle($delivery, $destination, ConversionResult::Unknown, 'Google says it took only part of the conversion'.($errors === [] ? '.' : ': '.$this->inWords($errors).'.')),
            'PROCESSING' => $this->askAgainLater($delivery, 'Google is still processing it.'),
            default => $this->askAgainLater($delivery, 'Google does not say yet what became of it.'),
        };
    }

    /**
     * @param  list<string>  $errors
     */
    private function settle(OutboundDelivery $delivery, ConversionDestination $destination, ConversionResult $result, ?string $detail, array $errors = []): void
    {
        $delivery->forceFill([
            'result' => $result,
            'result_detail' => $detail,
            'result_checks' => $delivery->result_checks + 1,
            'result_check_at' => null,
            'result_at' => now(),
        ])->save();

        $this->updateAlert($delivery, $destination, array_intersect($errors, self::SetupReasons) !== []);
    }

    private function askAgainLater(OutboundDelivery $delivery, string $reason): void
    {
        $checks = $delivery->result_checks + 1;
        $giveUpAt = Carbon::parse($delivery->completed_at)->addHours(self::GiveUpAfterHours);
        $isOver = now()->gte($giveUpAt);
        $wait = (int) round(min(self::LongestWaitMinutes, self::FirstCheckMinutes * self::Backoff ** $checks));

        $delivery->forceFill([
            'result' => $isOver ? ConversionResult::Unknown : ConversionResult::Waiting,
            'result_detail' => $isOver ? 'Google did not say within '.self::GiveUpAfterHours.' hours what became of it. Last answer: '.$reason : $reason,
            'result_checks' => $checks,
            'result_check_at' => $isOver ? null : now()->addMinutes($wait)->min($giveUpAt),
            'result_at' => $isOver ? now() : null,
        ])->save();
    }

    /**
     * A refusal is often about one lead (a click too old, a person Google
     * does not know) and then only counted. The organization is alerted when
     * the reason lies in the client's setup, or when every one of the latest
     * results is a refusal; the alert closes once none of them is.
     */
    private function updateAlert(OutboundDelivery $delivery, ConversionDestination $destination, bool $isSetupProblem): void
    {
        $key = 'conversions.refused.'.$destination->getKey();
        $latest = OutboundDelivery::query()
            ->where('idempotency_key', 'like', $destination->deliveryKeyPrefix().'%')
            ->whereIn('result', [ConversionResult::Accepted, ConversionResult::Refused])
            ->latest('result_at')
            ->latest('id')
            ->limit(self::LatestResults)
            ->pluck('result');
        $refused = $latest->filter(fn (ConversionResult $result): bool => $result === ConversionResult::Refused)->count();

        if ($isSetupProblem || ($delivery->result === ConversionResult::Refused && $refused === self::LatestResults)) {
            $this->alerts->raise(
                $key,
                AlertSeverity::Warning,
                'Google Ads refuses conversions',
                $destination->label().': '.$delivery->result_detail.' Once it is put right, send the refused conversions again under Integrations → Deliveries.',
                Integration::Google,
                ['conversion_destination' => $destination->getKey(), 'delivery' => $delivery->uuid],
            );

            return;
        }

        if ($delivery->result === ConversionResult::Accepted && $refused === 0) {
            $this->alerts->resolve($key, 'Google Ads accepts this client\'s conversions again.');
        }
    }

    /**
     * @param  array<string, mixed>  $answer
     * @return list<string>
     */
    private function reasons(array $answer, string $path): array
    {
        return collect((array) data_get($answer, $path, []))
            ->map(fn (mixed $count): mixed => data_get($count, 'reason'))
            ->filter(fn (mixed $reason): bool => is_string($reason) && preg_match('/^[A-Z0-9_]{1,120}$/', $reason) === 1)
            ->map(fn (string $reason): string => (string) preg_replace('/^PROCESSING_(ERROR|WARNING)_(REASON_)?/', '', $reason))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  list<string>  $reasons
     */
    private function inWords(array $reasons): string
    {
        return collect($reasons)
            ->map(fn (string $reason): string => isset(self::Reasons[$reason]) ? self::Reasons[$reason].' ('.$reason.')' : $reason)
            ->implode('; ');
    }

    private function retrieve(string $token, string $requestId): RemoteResponse
    {
        $url = rtrim((string) config('fynnhub.conversions.data_manager_url'), '/').'/requestStatus:retrieve';
        $started = hrtime(true);

        try {
            $response = Http::withToken($token)->acceptJson()->timeout((int) config('fynnhub.conversions.timeout'))->connectTimeout(5)
                ->withUserAgent('FynnHub/1.0')
                ->get($url, ['requestId' => $requestId]);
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

        $this->logger->record(Integration::Google, 'datamanager_status', 'GET', $url, $result->status, $result->durationMs, $result->successful(), $result->error);

        return $result;
    }
}

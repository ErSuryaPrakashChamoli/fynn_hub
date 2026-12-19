<?php

use App\Enums\AlertSeverity;
use App\Enums\AlertStatus;
use App\Enums\ConversionResult;
use App\Enums\DeliveryStatus;
use App\Enums\DeliveryTarget;
use App\Enums\Integration;
use App\Models\Alert;
use App\Models\ConversionDestination;
use App\Models\GoogleConnection;
use App\Models\HttpCallLog;
use App\Models\Organization;
use App\Models\OutboundDelivery;
use App\Models\Workspace;
use App\Services\Conversions\ConversionDestinations;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    $this->travelTo(CarbonImmutable::parse('2026-12-19 11:00', 'Asia/Kolkata'));
    $this->connection = GoogleConnection::factory()->create(['google_email' => 'agency.ads@gmail.com', 'access_token' => 'ya29.current', 'access_token_expires_at' => now()->addDays(3)]);
    $this->destination = ConversionDestination::factory()->googleAds()->create(['account_id' => '1234567890', 'google_connection_id' => $this->connection->id]);
});

/**
 * A conversion Google Ads took half an hour ago, so its result is due.
 *
 * @param  array<string, mixed>  $attributes
 */
function takenConversion(ConversionDestination $destination, array $attributes = []): OutboundDelivery
{
    return OutboundDelivery::factory()->create([
        'target' => DeliveryTarget::GoogleAdsConversions,
        'event' => 'conversion.qualified',
        'idempotency_key' => $destination->deliveryKeyPrefix().Str::ulid().':qualified',
        'status' => DeliveryStatus::Delivered,
        'completed_at' => now()->subMinutes(30),
        'remote_id' => 'request-1',
        'result' => ConversionResult::Waiting,
        'result_check_at' => now(),
        ...$attributes,
    ]);
}

/**
 * Google's answer about one conversion.
 *
 * @param  list<string>  $errors
 * @param  list<string>  $warnings
 * @return array<string, mixed>
 */
function conversionStatus(string $status, array $errors = [], array $warnings = []): array
{
    $answer = jsonFixture('conversions/data_manager_status', ['REQUEST_STATUS' => $status]);
    $counts = fn (array $reasons): array => array_map(fn (string $reason): array => ['recordCount' => '1', 'reason' => $reason, 'recordIndices' => [0]], $reasons);

    if ($errors !== []) {
        $answer['requestStatusPerDestination'][0]['errorInfo'] = ['errorCounts' => $counts($errors)];
    }

    if ($warnings !== []) {
        $answer['requestStatusPerDestination'][0]['warningInfo'] = ['warningCounts' => $counts($warnings)];
    }

    return $answer;
}

/**
 * Have Google give this answer about every conversion.
 *
 * @param  array<string, mixed>  $answer
 */
function googleSays(array $answer, int $status = 200): void
{
    Http::swap((new Factory)->preventStrayRequests());
    Http::fake(['datamanager.googleapis.com/v1/requestStatus:retrieve*' => Http::response($answer, $status)]);
}

it('asks Google with the request ID and the same Google account, and keeps that it accepted the conversion', function () {
    $delivery = takenConversion($this->destination, ['remote_id' => 'a1b2/c3 d4']);
    googleSays(conversionStatus('SUCCESS'));

    $this->artisan('fynnhub:conversion-results')->expectsOutputToContain('1 accepted, 0 refused, 0 not known, 0 still awaited, 0 failure(s).')->assertSuccessful();

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
        && $request->url() === 'https://datamanager.googleapis.com/v1/requestStatus:retrieve?requestId=a1b2%2Fc3%20d4'
        && $request->header('Authorization') === ['Bearer ya29.current']
        && $request->body() === '');
    expect($delivery->fresh())
        ->result->toBe(ConversionResult::Accepted)
        ->result_detail->toBeNull()
        ->result_check_at->toBeNull()
        ->result_checks->toBe(1)
        ->status->toBe(DeliveryStatus::Delivered)
        ->and($delivery->fresh()->result_at->equalTo(now()))->toBeTrue()
        ->and(HttpCallLog::query()->sole())->integration->toBe(Integration::Google)->operation->toBe('datamanager_status')->successful->toBeTrue();
});

it('does not ask before the result is due, nor about a conversion whose result is known', function () {
    takenConversion($this->destination, ['result_check_at' => now()->addSecond()]);
    takenConversion($this->destination, ['result' => ConversionResult::Accepted, 'result_check_at' => null]);
    Http::fake();

    $this->artisan('fynnhub:conversion-results')->assertSuccessful();

    Http::assertNothingSent();
});

it('reads what Google says became of a conversion', function (array $answer, ConversionResult $result, ?string $detail) {
    $delivery = takenConversion($this->destination);
    googleSays($answer);

    $this->artisan('fynnhub:conversion-results')->assertSuccessful();

    expect($delivery->fresh())->result->toBe($result)->result_detail->toBe($detail)->result_check_at->toBeNull();
})->with([
    'accepted with a warning' => [fn () => conversionStatus('SUCCESS', warnings: ['PROCESSING_WARNING_REASON_INTERNAL_ERROR']), ConversionResult::Accepted, 'Accepted, but Google ignored part of it: an error inside Google; send it again (INTERNAL_ERROR).'],
    'refused for a reason FLI explains' => [fn () => conversionStatus('FAILED', ['PROCESSING_ERROR_REASON_EXPIRED_CLICK']), ConversionResult::Refused, 'Google refused it: the ad click is older than the conversion action counts (EXPIRED_CLICK).'],
    'refused for two reasons, one named without the usual prefix' => [fn () => conversionStatus('FAILED', ['PROCESSING_ERROR_OPERATING_ACCOUNT_MISMATCH_FOR_AD_IDENTIFIER', 'PROCESSING_ERROR_REASON_CLICK_NOT_FOUND']), ConversionResult::Refused, 'Google refused it: the ad click belongs to another Google Ads account (OPERATING_ACCOUNT_MISMATCH_FOR_AD_IDENTIFIER); no ad click matches the details sent (CLICK_NOT_FOUND).'],
    'refused for a reason Google added later' => [fn () => conversionStatus('FAILED', ['PROCESSING_ERROR_REASON_SOMETHING_NEW']), ConversionResult::Refused, 'Google refused it: SOMETHING_NEW.'],
    'refused without a reason' => [fn () => conversionStatus('FAILED'), ConversionResult::Refused, 'Google refused it without saying why.'],
    'already there from an earlier attempt' => [fn () => conversionStatus('FAILED', ['PROCESSING_ERROR_REASON_DUPLICATE_TRANSACTION_ID']), ConversionResult::Accepted, 'Google already had this conversion from an earlier attempt.'],
    'taken in part' => [fn () => conversionStatus('PARTIAL_SUCCESS', ['PROCESSING_ERROR_REASON_INVALID_GCLID']), ConversionResult::Unknown, 'Google says it took only part of the conversion: the Google click ID (gclid) could not be read (INVALID_GCLID).'],
]);

it('asks again ever less often while Google is processing, and gives up after 24 hours without calling it accepted', function () {
    $delivery = takenConversion($this->destination);
    $sentAt = $delivery->completed_at;
    googleSays(conversionStatus('PROCESSING'));
    $minutesAfterSending = [];

    while (($delivery = $delivery->fresh())->result_check_at !== null && count($minutesAfterSending) < 50) {
        $this->travelTo($delivery->result_check_at);
        $minutesAfterSending[] = (int) $sentAt->diffInMinutes(now());
        $this->artisan('fynnhub:conversion-results')->assertSuccessful();
    }

    expect(array_slice($minutesAfterSending, 0, 6))->toBe([30, 69, 120, 180, 240, 300])
        ->and(end($minutesAfterSending))->toBe(24 * 60)
        ->and($delivery)->result->toBe(ConversionResult::Unknown)
        ->result_checks->toBe(count($minutesAfterSending))
        ->result_detail->toBe('Google did not say within 24 hours what became of it. Last answer: Google is still processing it.')
        ->and(Alert::query()->count())->toBe(0);
});

it('asks a last time when the 24 hours are up, however soon that is', function () {
    $delivery = takenConversion($this->destination, ['completed_at' => now()->subHours(23)->subMinutes(50)]);
    googleSays(conversionStatus('PROCESSING'));

    $this->artisan('fynnhub:conversion-results')->assertSuccessful();

    expect($delivery->fresh()->result)->toBe(ConversionResult::Waiting)
        ->and($delivery->fresh()->result_check_at->equalTo(now()->addMinutes(10)))->toBeTrue();
});

it('keeps asking when it gets no usable answer, saying why', function (Closure $answer, string $detail) {
    $delivery = takenConversion($this->destination);
    Http::fake(['datamanager.googleapis.com/v1/requestStatus:retrieve*' => $answer]);

    $this->artisan('fynnhub:conversion-results')->expectsOutputToContain('1 still awaited')->assertSuccessful();

    expect($delivery->fresh())->result->toBe(ConversionResult::Waiting)->result_detail->toBe($detail)->result_checks->toBe(1)
        ->and($delivery->fresh()->result_check_at->equalTo(now()->addMinutes(39)))->toBeTrue();
})->with([
    'no access to the Google Ads account' => [fn () => Http::response(googleApiError(403, 'PERMISSION_DENIED', 'The caller does not have permission'), 403), 'Google answered 403. The caller does not have permission'],
    'a server error' => [fn () => Http::response('', 503), 'Google answered 503.'],
    'Google out of reach' => [fn () => throw new ConnectionException('Connection timed out'), 'Could not reach Google: Connection timed out'],
    'a status Google does not know itself' => [fn () => Http::response(conversionStatus('REQUEST_STATUS_UNKNOWN')), 'Google does not say yet what became of it.'],
    'a web page instead of an answer' => [fn () => Http::response('<html>Sign in</html>'), 'Google does not say yet what became of it.'],
]);

it('leaves the rest of a destination\'s conversions for the next round only when Google itself is in trouble', function (int $status, int $asked) {
    $this->connection->update(['refresh_token' => 'refresh']);
    takenConversion($this->destination, ['result_check_at' => now()->subMinutes(2)]);
    $next = takenConversion($this->destination, ['result_check_at' => now()->subMinute()]);
    googleSays(googleApiError($status, 'STATUS', 'No.'), $status);

    $this->artisan('fynnhub:conversion-results')->assertSuccessful();

    Http::assertSentCount($asked);
    expect($next->fresh()->result_checks)->toBe($asked - 1);
})->with([
    'a server error' => [503, 1],
    'over the quota' => [429, 1],
    'a sign-in refused' => [401, 1],
    'no access to this account' => [403, 2],
]);

it('renews the access token on the next look after Google refuses it', function () {
    takenConversion($this->destination);
    googleSays(googleApiError(401, 'UNAUTHENTICATED', 'Invalid credentials.'), 401);

    $this->artisan('fynnhub:conversion-results')->assertSuccessful();

    expect($this->connection->fresh()->access_token_expires_at)->toBeNull();
});

it('waits for a disconnected Google account to come back, and says so when it did not in time', function () {
    $this->connection->update(['is_active' => false]);
    $recent = takenConversion($this->destination);
    $old = takenConversion($this->destination, ['completed_at' => now()->subHours(24)]);
    Http::fake();

    $this->artisan('fynnhub:conversion-results')->expectsOutputToContain('0 accepted, 0 refused, 1 not known, 1 still awaited')->assertSuccessful();

    Http::assertNothingSent();
    $reason = 'The Google account agency.ads@gmail.com is disconnected. Connect it again under Integrations → Google accounts.';
    expect($recent->fresh())->result->toBe(ConversionResult::Waiting)->result_detail->toBe($reason)
        ->and($old->fresh())->result->toBe(ConversionResult::Unknown)->result_detail->toBe('Google did not say within 24 hours what became of it. Last answer: '.$reason);
});

it('alerts at once when the reason lies in the client\'s Google Ads account', function () {
    $delivery = takenConversion($this->destination);
    googleSays(conversionStatus('FAILED', ['PROCESSING_ERROR_REASON_DESTINATION_ACCOUNT_ENHANCED_CONVERSIONS_TERMS_NOT_SIGNED']));

    $this->artisan('fynnhub:conversion-results')->assertSuccessful();

    expect(Alert::query()->sole())
        ->key->toBe('conversions.refused.'.$this->destination->id)
        ->severity->toBe(AlertSeverity::Warning)
        ->integration->toBe(Integration::Google)
        ->message->toBe('Google Ads 123-456-7890: Google refused it: the terms for enhanced conversions have not been accepted in the Google Ads account (DESTINATION_ACCOUNT_ENHANCED_CONVERSIONS_TERMS_NOT_SIGNED). Once it is put right, send the refused conversions again under Integrations → Deliveries.')
        ->context->toBe(['conversion_destination' => $this->destination->id, 'delivery' => $delivery->uuid]);
});

it('alerts about refusals that concern single leads only once the latest five results are all refusals', function () {
    takenConversion($this->destination, ['result' => ConversionResult::Accepted, 'result_check_at' => null, 'result_at' => now()->subHour()]);
    googleSays(conversionStatus('FAILED', ['PROCESSING_ERROR_REASON_CLICK_NOT_FOUND']));
    foreach (range(1, 4) as $ignored) {
        takenConversion($this->destination);
    }
    $this->artisan('fynnhub:conversion-results')->assertSuccessful();
    expect(Alert::query()->count())->toBe(0);

    takenConversion($this->destination);
    $this->artisan('fynnhub:conversion-results')->assertSuccessful();

    expect(Alert::query()->sole()->status)->toBe(AlertStatus::Open);
});

it('closes the alert only once none of the latest five results is a refusal', function () {
    takenConversion($this->destination);
    googleSays(conversionStatus('FAILED', ['PROCESSING_ERROR_REASON_NO_CONSENT']));
    $this->artisan('fynnhub:conversion-results')->assertSuccessful();
    googleSays(conversionStatus('SUCCESS'));

    $this->travel(1)->minutes();
    foreach (range(1, 4) as $ignored) {
        takenConversion($this->destination);
    }
    $this->artisan('fynnhub:conversion-results')->assertSuccessful();
    expect(Alert::query()->sole()->status)->toBe(AlertStatus::Open);

    takenConversion($this->destination);
    $this->artisan('fynnhub:conversion-results')->assertSuccessful();
    expect(Alert::query()->sole()->status)->toBe(AlertStatus::Resolved);
});

it('asks for every organization through its own Google account', function () {
    $own = takenConversion($this->destination);
    $other = TenantContext::run(Organization::factory()->create(), fn (): OutboundDelivery => takenConversion(ConversionDestination::factory()->googleAds()->create([
        'google_connection_id' => GoogleConnection::factory()->create(['access_token' => 'ya29.other', 'access_token_expires_at' => now()->addHour()])->id,
    ]), ['remote_id' => 'request-2']));
    googleSays(conversionStatus('SUCCESS'));

    TenantContext::forget();
    $this->artisan('fynnhub:conversion-results')->assertSuccessful();

    expect(Http::recorded()->map(fn (array $call): array => [$call[0]['requestId'], $call[0]->header('Authorization')[0]])->all())
        ->toBe([['request-1', 'Bearer ya29.current'], ['request-2', 'Bearer ya29.other']])
        ->and(OutboundDelivery::query()->withoutGlobalScopes()->whereKey([$own->id, $other->id])->pluck('result')->all())->toBe([ConversionResult::Accepted, ConversionResult::Accepted]);
});

it('goes on with the other destinations when one cannot be read, and fails so the operator sees it', function () {
    takenConversion($this->destination);
    DB::table('google_connections')->where('id', $this->connection->id)->update(['access_token' => 'not-encrypted']);
    $readable = takenConversion(ConversionDestination::factory()->googleAds()->create([
        'workspace_id' => Workspace::factory()->create()->id,
        'google_connection_id' => GoogleConnection::factory()->create(['access_token' => 'ya29.second', 'access_token_expires_at' => now()->addHour()])->id,
    ]));
    googleSays(conversionStatus('SUCCESS'));

    $this->artisan('fynnhub:conversion-results')->expectsOutputToContain('1 accepted, 0 refused, 0 not known, 0 still awaited, 1 failure(s).')->assertFailed();

    expect($readable->fresh()->result)->toBe(ConversionResult::Accepted);
});

it('counts the results of the last 30 days of a Google Ads destination, and has none for other platforms', function () {
    foreach ([ConversionResult::Accepted, ConversionResult::Accepted, ConversionResult::Refused, ConversionResult::Waiting, ConversionResult::Unknown, null] as $result) {
        takenConversion($this->destination, ['result' => $result]);
    }
    takenConversion($this->destination, ['result' => ConversionResult::Refused])->forceFill(['created_at' => now()->subDays(31)])->save();

    expect(app(ConversionDestinations::class)->results($this->destination))->toBe(['accepted' => 2, 'refused' => 1, 'awaited' => 1, 'not_known' => 1])
        ->and(app(ConversionDestinations::class)->results(ConversionDestination::factory()->ga4()->create()))->toBeNull();
});

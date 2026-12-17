<?php

use App\Enums\AlertSeverity;
use App\Enums\AlertStatus;
use App\Enums\ConversionPlatform;
use App\Enums\DeliveryStatus;
use App\Enums\DeliveryTarget;
use App\Enums\Integration;
use App\Models\Alert;
use App\Models\ConversionDestination;
use App\Models\GoogleConnection;
use App\Models\HttpCallLog;
use App\Models\Organization;
use App\Models\OutboundDelivery;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Conversions\ConversionDestinations;
use App\Services\Monitoring\AlertManager;
use App\Services\Platform\WorkspaceManager;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    $this->travelTo(CarbonImmutable::parse('2026-12-17 10:00', 'Asia/Kolkata'));
    config(['fynnhub.meta.graph_version' => 'v27.0']);
    $this->client = app(WorkspaceManager::class)->defaultFor((int) TenantContext::id());
    $this->admin = User::factory()->create();
});

/**
 * Connect a GA4 property for the default client with the given details.
 *
 * @param  array<string, ?string>  $stages
 */
function connectGa4(array $stages = ['received' => 'generate_lead'], string $measurementId = 'g-abc123def4', string $secret = 'Ab1_cD2-eF3gH4iJ', ?int $workspaceId = null): ConversionDestination
{
    return app(ConversionDestinations::class)->connect(
        $workspaceId ?? test()->client->id,
        ConversionPlatform::Ga4,
        $measurementId,
        $secret,
        $stages,
        false,
        null,
        test()->admin,
    );
}

/**
 * A conversion queued for the destination, in the given state.
 */
function waitingConversion(ConversionDestination $destination, DeliveryStatus $status, string $stage = 'received'): OutboundDelivery
{
    return OutboundDelivery::factory()->create([
        'target' => $destination->platform->target(),
        'event' => 'conversion.'.$stage,
        'idempotency_key' => $destination->deliveryKeyPrefix().fake()->unique()->numberBetween(1, 99999).':'.$stage,
        'payload' => ['destination_id' => $destination->id, 'stage' => $stage, 'occurred_at' => now()->toIso8601String()],
        'status' => $status,
    ]);
}

it('connects a GA4 property, keeping the API secret encrypted and out of sight', function () {
    $destination = connectGa4(['received' => ' generate_lead ', 'qualified' => 'qualify_lead', 'approved' => '']);

    expect($destination->fresh())
        ->platform->toBe(ConversionPlatform::Ga4)
        ->account_id->toBe('G-ABC123DEF4')
        ->secret->toBe('Ab1_cD2-eF3gH4iJ')
        ->stages->toBe(['received' => 'generate_lead', 'qualified' => 'qualify_lead'])
        ->is_active->toBeTrue()
        ->created_by_user_id->toBe($this->admin->id)
        ->and($destination->toArray())->not->toHaveKey('secret')
        ->and(ConversionDestination::query()->toBase()->value('secret'))->not->toContain('Ab1_cD2');
});

it('connects a Meta dataset with its test event code', function () {
    $destination = app(ConversionDestinations::class)->connect($this->client->id, ConversionPlatform::Meta, ' 987654321012345 ', 'EAAG-dataset-token', ConversionPlatform::Meta->defaultStages(), true, 'TEST12345', $this->admin);

    expect($destination)
        ->account_id->toBe('987654321012345')
        ->test_event_code->toBe('TEST12345')
        ->send_values->toBeTrue()
        ->stages->toBe(ConversionPlatform::Meta->defaultStages());
});

it('refuses details the platform would not accept', function (ConversionPlatform $platform, string $accountId, string $secret, array $stages, ?string $testCode, string $field) {
    expect(fn () => app(ConversionDestinations::class)->connect($this->client->id, $platform, $accountId, $secret, $stages, false, $testCode, $this->admin))
        ->toThrow(ValidationException::class);

    try {
        app(ConversionDestinations::class)->connect($this->client->id, $platform, $accountId, $secret, $stages, false, $testCode, $this->admin);
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey($field);
    }

    expect(ConversionDestination::query()->count())->toBe(0);
})->with([
    'a GA4 property ID instead of the measurement ID' => [ConversionPlatform::Ga4, '345678901', 'Ab1_cD2-eF3gH4iJ', ['received' => 'generate_lead'], null, 'account_id'],
    'a GA4 secret with spaces' => [ConversionPlatform::Ga4, 'G-ABC123DEF4', 'not a secret', ['received' => 'generate_lead'], null, 'secret'],
    'a GA4 event name starting with a digit' => [ConversionPlatform::Ga4, 'G-ABC123DEF4', 'Ab1_cD2-eF3gH4iJ', ['received' => '1st_lead'], null, 'stages.received'],
    'a GA4 event name GA4 keeps' => [ConversionPlatform::Ga4, 'G-ABC123DEF4', 'Ab1_cD2-eF3gH4iJ', ['qualified' => 'session_start'], null, 'stages.qualified'],
    'a GA4 event name with a reserved prefix' => [ConversionPlatform::Ga4, 'G-ABC123DEF4', 'Ab1_cD2-eF3gH4iJ', ['qualified' => 'google_lead'], null, 'stages.qualified'],
    'a GA4 event name over 40 characters' => [ConversionPlatform::Ga4, 'G-ABC123DEF4', 'Ab1_cD2-eF3gH4iJ', ['received' => str_repeat('a', 41)], null, 'stages.received'],
    'no stage at all' => [ConversionPlatform::Ga4, 'G-ABC123DEF4', 'Ab1_cD2-eF3gH4iJ', ['received' => ' '], null, 'stages'],
    'a Meta dataset ID with letters' => [ConversionPlatform::Meta, 'pixel-123', 'EAAG-dataset-token', ['received' => 'Lead'], null, 'account_id'],
    'a Meta token with a space' => [ConversionPlatform::Meta, '987654321012345', 'EAAG dataset token', ['received' => 'Lead'], null, 'secret'],
    'a Meta event name with a hyphen' => [ConversionPlatform::Meta, '987654321012345', 'EAAG-dataset-token', ['received' => 'Qualified-Lead'], null, 'stages.received'],
    'a Meta test code with symbols' => [ConversionPlatform::Meta, '987654321012345', 'EAAG-dataset-token', ['received' => 'Lead'], 'TEST-123!', 'test_event_code'],
]);

it('refuses a client other than the organization\'s own', function () {
    $other = TenantContext::run(null, fn () => Workspace::factory()->create(['organization_id' => Organization::factory()->create()->id]));

    expect(fn () => connectGa4(workspaceId: $other->id))->toThrow(ValidationException::class, 'Choose one of your clients.');
});

it('lets a client report to each platform once', function () {
    connectGa4();

    expect(fn () => connectGa4(measurementId: 'G-ZZZ999YYY8'))
        ->toThrow(ValidationException::class, 'This client already reports to Google Analytics 4. Change that destination instead.');

    app(ConversionDestinations::class)->connect($this->client->id, ConversionPlatform::Meta, '987654321012345', 'EAAG-dataset-token', ['received' => 'Lead'], false, null, $this->admin);

    expect(ConversionDestination::query()->count())->toBe(2);
});

it('changes the stages reported and whether amounts go with them', function () {
    $destination = connectGa4();

    app(ConversionDestinations::class)->update($destination, ['qualified' => 'qualify_lead', 'disbursed' => 'close_convert_lead'], true, 'TEST1');

    expect($destination->fresh())
        ->stages->toBe(['qualified' => 'qualify_lead', 'disbursed' => 'close_convert_lead'])
        ->send_values->toBeTrue()
        ->test_event_code->toBeNull()
        ->and(fn () => app(ConversionDestinations::class)->update($destination, ['qualified' => 'ga_qualified'], false, null))
        ->toThrow(ValidationException::class);
});

it('asks GA4\'s validation server about the events and keeps what it found', function (string $fixture, ?string $kept) {
    $destination = connectGa4(['received' => 'generate_lead', 'qualified' => 'qualify_lead']);
    Http::fake(['www.google-analytics.com/debug/*' => Http::response(jsonFixture('conversions/'.$fixture))]);

    app(ConversionDestinations::class)->test($destination);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://www.google-analytics.com/debug/mp/collect?measurement_id=G-ABC123DEF4&api_secret=Ab1_cD2-eF3gH4iJ'
        && $request['validation_behavior'] === 'ENFORCE_RECOMMENDATIONS'
        && array_column($request['events'], 'name') === ['generate_lead', 'qualify_lead']);
    expect($destination->fresh())
        ->checked_at->not->toBeNull()
        ->last_error->toBe($kept);
})->with([
    'nothing wrong' => ['ga4_validation_clean', null],
    'an invalid name' => ['ga4_validation_messages', 'Google Analytics found: Event at index: [0] has invalid name [_badEventName]. Names must start with an alphabetic character.'],
]);

it('keeps the reason when GA4\'s validation server cannot be asked', function () {
    $destination = connectGa4();
    Http::fake(['www.google-analytics.com/debug/*' => Http::response(null, 500)]);

    app(ConversionDestinations::class)->test($destination);

    expect($destination->fresh()->last_error)->toBe('Could not ask Google Analytics: Google Analytics answered 500.');
});

it('sends Meta a test event only under the dataset\'s test event code', function () {
    $destination = app(ConversionDestinations::class)->connect($this->client->id, ConversionPlatform::Meta, '987654321012345', 'EAAG-dataset-token', ['qualified' => 'QualifiedLead'], false, null, $this->admin);
    Http::fake(['graph.facebook.com/*' => Http::response(jsonFixture('conversions/meta_events_received', ['RECEIVED' => '1']))]);

    expect(fn () => app(ConversionDestinations::class)->test($destination))->toThrow(ValidationException::class);
    Http::assertNothingSent();

    app(ConversionDestinations::class)->update($destination, ['qualified' => 'QualifiedLead'], false, 'TEST12345');
    app(ConversionDestinations::class)->test($destination->fresh());

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://graph.facebook.com/v27.0/987654321012345/events?access_token=EAAG-dataset-token'
        && $request['test_event_code'] === 'TEST12345'
        && $request['data'][0]['event_name'] === 'QualifiedLead'
        && str_starts_with($request['data'][0]['event_id'], 'fli-test-'));
    expect($destination->fresh())->checked_at->not->toBeNull()->last_error->toBeNull();
});

it('keeps Meta\'s refusal of the test event', function () {
    $destination = ConversionDestination::factory()->meta()->create(['test_event_code' => 'TEST12345']);
    Http::fake(['graph.facebook.com/*' => Http::response(jsonFixture('conversions/meta_error', ['CODE' => '100', 'TRANSIENT' => 'false', 'MESSAGE' => 'Invalid parameter', 'TITLE' => 'Invalid', 'USER_MESSAGE' => 'Unknown dataset.']), 400)]);

    app(ConversionDestinations::class)->test($destination);

    expect($destination->fresh()->last_error)->toBe('Meta refused the event (100): Unknown dataset.');
});

it('replaces the secret after checking its form, and clears the token alert', function () {
    $destination = ConversionDestination::factory()->meta()->create();
    app(AlertManager::class)->raise('conversions.token_invalid.'.$destination->id, AlertSeverity::Critical, 'Token', 'Dead', Integration::Meta);

    expect(fn () => app(ConversionDestinations::class)->replaceSecret($destination, 'with spaces in it'))->toThrow(ValidationException::class);

    app(ConversionDestinations::class)->replaceSecret($destination, ' EAAG-new-token ');

    expect($destination->fresh()->secret)->toBe('EAAG-new-token')
        ->and(Alert::query()->where('key', 'conversions.token_invalid.'.$destination->id)->sole()->status)->toBe(AlertStatus::Resolved);
});

it('cancels only its own waiting conversions when a destination is switched off', function () {
    $destination = ConversionDestination::factory()->create();
    $other = ConversionDestination::factory()->meta()->create();
    $pending = waitingConversion($destination, DeliveryStatus::Pending);
    $retrying = waitingConversion($destination, DeliveryStatus::Retrying, 'qualified');
    $sent = waitingConversion($destination, DeliveryStatus::Delivered, 'approved');
    $othersWaiting = waitingConversion($other, DeliveryStatus::Pending);

    expect(app(ConversionDestinations::class)->setActive($destination, false))->toBe(2)
        ->and($pending->fresh())->status->toBe(DeliveryStatus::Cancelled)->last_error->toBe('Cancelled: reporting to Google Analytics 4 '.$destination->account_id.' was switched off.')
        ->and($retrying->fresh()->status)->toBe(DeliveryStatus::Cancelled)
        ->and($sent->fresh()->status)->toBe(DeliveryStatus::Delivered)
        ->and($othersWaiting->fresh()->status)->toBe(DeliveryStatus::Pending)
        ->and(app(ConversionDestinations::class)->setActive($destination, true))->toBe(0)
        ->and($destination->fresh()->is_active)->toBeTrue();
});

it('sums up the last 30 days of a destination\'s conversions', function () {
    $destination = ConversionDestination::factory()->create();
    waitingConversion($destination, DeliveryStatus::Delivered);
    waitingConversion($destination, DeliveryStatus::Delivered);
    waitingConversion($destination, DeliveryStatus::Retrying);
    waitingConversion($destination, DeliveryStatus::Cancelled);
    waitingConversion($destination, DeliveryStatus::Rejected);
    waitingConversion($destination, DeliveryStatus::Failed);
    $this->travel(-31)->days();
    waitingConversion($destination, DeliveryStatus::Failed);
    $this->travelBack();
    $this->travelTo(CarbonImmutable::parse('2026-12-17 10:00', 'Asia/Kolkata'));
    waitingConversion(ConversionDestination::factory()->meta()->create(), DeliveryStatus::Failed);

    expect(app(ConversionDestinations::class)->summary($destination))->toBe(['sent' => 2, 'waiting' => 1, 'not_sent' => 2, 'failed' => 1])
        ->and(DeliveryTarget::Ga4->conversionPlatform())->toBe(ConversionPlatform::Ga4);
});

/**
 * Connect the default client's Google Ads account through a Google account.
 *
 * @param  array<string, ?string>  $stages
 */
function connectGoogleAds(?int $googleConnectionId, string $customerId = '123-456-7890', array $stages = ['qualified' => '6543210001', 'disbursed' => ' 6543210003 '], ?string $loginAccountId = null): ConversionDestination
{
    return app(ConversionDestinations::class)->connect(
        test()->client->id,
        ConversionPlatform::GoogleAds,
        $customerId,
        null,
        $stages,
        false,
        null,
        test()->admin,
        $googleConnectionId,
        $loginAccountId,
    );
}

it('connects a Google Ads account through a connected Google account, each stage to a conversion action', function () {
    $google = GoogleConnection::factory()->create();

    $destination = connectGoogleAds($google->id, ' 123-456-7890 ', loginAccountId: '987-654-3210');

    expect($destination->fresh())
        ->platform->toBe(ConversionPlatform::GoogleAds)
        ->account_id->toBe('1234567890')
        ->login_account_id->toBe('9876543210')
        ->google_connection_id->toBe($google->id)
        ->secret->toBeNull()
        ->stages->toBe(['qualified' => '6543210001', 'disbursed' => '6543210003'])
        ->label()->toBe('Google Ads 123-456-7890');
});

it('refuses Google Ads details Google would not accept', function (Closure $connection, string $customerId, array $stages, ?string $login, string $field, string $message) {
    expect(fn () => connectGoogleAds($connection(), $customerId, $stages, $login))
        ->toThrow(fn (ValidationException $exception) => expect($exception->errors()[$field] ?? null)->toBe([$message]));

    expect(ConversionDestination::query()->count())->toBe(0);
})->with([
    'a customer ID of 9 digits' => [fn () => GoogleConnection::factory()->create()->id, '123-456-789', ['qualified' => '1'], null, 'account_id', 'The customer ID is the 10-digit number at the top of Google Ads, such as 123-456-7890.'],
    'a conversion action name instead of its ID' => [fn () => GoogleConnection::factory()->create()->id, '1234567890', ['qualified' => 'Qualified lead'], null, 'stages.qualified', 'Enter the conversion action\'s ID, a number: in Google Ads it is the ctId in the address of the conversion action\'s page.'],
    'a manager account of letters' => [fn () => GoogleConnection::factory()->create()->id, '1234567890', ['qualified' => '1'], 'manager', 'login_account_id', 'The manager account ID is the 10-digit number of the manager account you sign in through, such as 987-654-3210. Leave it empty when the Google account has access to the Google Ads account itself.'],
    'no Google account' => [fn () => null, '1234567890', ['qualified' => '1'], null, 'google_connection_id', 'Choose a Google account connected under Integrations → Google accounts.'],
    'another organization\'s Google account' => [fn () => TenantContext::run(Organization::factory()->create(), fn (): int => GoogleConnection::factory()->create()->id), '1234567890', ['qualified' => '1'], null, 'google_connection_id', 'Choose a Google account connected under Integrations → Google accounts.'],
    'a Google account Google stopped accepting' => [fn () => GoogleConnection::factory()->inactive()->create(['google_email' => 'old@gmail.com'])->id, '1234567890', ['qualified' => '1'], null, 'google_connection_id', 'Google no longer accepts old@gmail.com. Connect it again under Integrations → Google accounts, or choose another.'],
    'a Google account without Google Ads access' => [fn () => GoogleConnection::factory()->onlyFor(GoogleConnection::AnalyticsScope, GoogleConnection::SearchConsoleScope)->create(['google_email' => 'reports@gmail.com'])->id, '1234567890', ['qualified' => '1'], null, 'google_connection_id', 'reports@gmail.com has not given FLI access to Google Ads conversions. Connect it again under Integrations → Google accounts with that box ticked, or choose another.'],
]);

it('moves a Google Ads destination to another Google account, but only a Google Ads one', function () {
    $destination = connectGoogleAds(GoogleConnection::factory()->create()->id);
    $other = GoogleConnection::factory()->create();

    app(ConversionDestinations::class)->useGoogleAccount($destination, $other->id, '987 654 3210');

    expect($destination->fresh())->google_connection_id->toBe($other->id)->login_account_id->toBe('9876543210')
        ->and(fn () => app(ConversionDestinations::class)->useGoogleAccount(connectGa4(), $other->id, null))->toThrow(ValidationException::class)
        ->and(fn () => app(ConversionDestinations::class)->replaceSecret($destination, 'anything-at-all'))->toThrow(ValidationException::class, 'Google Ads destinations send through a connected Google account; there is no secret to replace.');
});

it('checks the Google account and manager account a destination is moved to', function (Closure $connection, ?string $login, string $field) {
    $destination = connectGoogleAds($googleId = GoogleConnection::factory()->create()->id);

    expect(fn () => app(ConversionDestinations::class)->useGoogleAccount($destination, $connection(), $login))
        ->toThrow(fn (ValidationException $exception) => expect($exception->errors())->toHaveKey($field));

    expect($destination->fresh())->google_connection_id->toBe($googleId)->login_account_id->toBeNull();
})->with([
    'a Google account Google stopped accepting' => [fn (): int => GoogleConnection::factory()->inactive()->create()->id, null, 'google_connection_id'],
    'no Google account' => [fn (): ?int => null, null, 'google_connection_id'],
    'a manager account of 9 digits' => [fn (): int => GoogleConnection::factory()->create()->id, '987-654-321', 'login_account_id'],
]);

it('keeps Google account details only on Google Ads destinations', function () {
    $google = GoogleConnection::factory()->create();

    $destination = app(ConversionDestinations::class)->connect($this->client->id, ConversionPlatform::Ga4, 'G-ABC123DEF4', 'Ab1_cD2-eF3gH4iJ', ['received' => 'generate_lead'], false, null, $this->admin, $google->id, '987-654-3210');

    expect($destination->fresh())->google_connection_id->toBeNull()->login_account_id->toBeNull();
});

it('asks Google Ads to check a conversion without recording it, and keeps what it found', function (int $status, array $answer, ?string $kept) {
    $destination = connectGoogleAds(GoogleConnection::factory()->create(['access_token' => 'ya29.current'])->id);
    Http::fake(['datamanager.googleapis.com/*' => Http::response($answer, $status)]);

    app(ConversionDestinations::class)->test($destination);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://datamanager.googleapis.com/v1/events:ingest'
        && $request['validateOnly'] === true
        && $request['destinations'][0]['productDestinationId'] === '6543210001'
        && $request['events'][0]['userData']['userIdentifiers'] === [['emailAddress' => hash('sha256', 'fli-setup-check@example.com')]]);
    expect($destination->fresh())->checked_at->not->toBeNull()->last_error->toBe($kept)
        ->and(HttpCallLog::query()->sole()->operation)->toBe('datamanager_validate');
})->with([
    'nothing wrong' => [200, ['requestId' => 'r-1'], null],
    'a warning' => [200, ['requestId' => 'r-1', 'fieldWarnings' => [['fieldPath' => 'events[0].event_source']]], 'Google Ads accepted the check but warned: [{"fieldPath":"events[0].event_source"}]'],
    'an unknown conversion action' => [400, ['error' => ['code' => 400, 'message' => 'Request contains an invalid argument.', 'status' => 'INVALID_ARGUMENT']], 'Google Ads refused the conversion (400): Request contains an invalid argument.'],
]);

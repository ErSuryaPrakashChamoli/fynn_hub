<?php

use App\Enums\AdPlatform;
use App\Enums\AlertSeverity;
use App\Enums\AlertStatus;
use App\Enums\Integration;
use App\Models\AdPlatformConnection;
use App\Models\Alert;
use App\Models\Organization;
use App\Services\Ads\AdPlatformConnections;
use App\Services\Ads\AdPlatformException;
use App\Services\LinkedIn\LinkedInOAuth;
use App\Services\Microsoft\MicrosoftAdsOAuth;
use App\Services\Monitoring\AlertManager;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    $this->travelTo(CarbonImmutable::parse('2026-12-17 11:00', 'Asia/Kolkata'));
    config([
        'fynnhub.linkedin_ads.client_id' => '86fli0linkedin',
        'fynnhub.linkedin_ads.client_secret' => 'WPL_AP1.test-client-secret',
        'fynnhub.microsoft_ads.client_id' => '00000000-0000-0000-0000-00000000f11a',
        'fynnhub.microsoft_ads.client_secret' => 'fli~test~client~secret',
        'fynnhub.microsoft_ads.developer_token' => 'FLI0DEV0TOKEN',
    ]);
    $this->connections = app(AdPlatformConnections::class);
    $this->oauth = app(LinkedInOAuth::class);
});

/**
 * LinkedIn answers the member lookup with the given response.
 */
function answerLinkedInMember(?Closure $answer = null): void
{
    Http::fake(['api.linkedin.com/rest/adAccountUsers*' => $answer ?? Http::response(jsonFixture('linkedin/ad_account_users'))]);
}

/**
 * Microsoft Advertising answers the user lookup with the given response.
 */
function answerMicrosoftUser(?Closure $answer = null): void
{
    Http::fake(['clientcenter.api.bingads.microsoft.com/CustomerManagement/v13/User/Query' => $answer ?? Http::response(jsonFixture('microsoft/user'))]);
}

it('uses the stored access token while it lasts', function () {
    Http::fake();
    $connection = AdPlatformConnection::factory()->create(['access_token' => 'AQV-current', 'access_token_expires_at' => now()->addMinutes(2)]);

    expect($this->oauth->accessToken($connection))->toBe('AQV-current');

    Http::assertNothingSent();
});

it('switches a member off with a critical alert when access that cannot be renewed ran out', function (?string $expiresIn, string $reason) {
    Http::fake();
    $connection = AdPlatformConnection::factory()->create(['name' => 'Priya (LinkedIn)', 'access_token_expires_at' => $expiresIn === null ? null : now()->add($expiresIn)]);
    TenantContext::run($this->organization, fn () => app(AlertManager::class)->raise($connection->expiringAlertKey(), AlertSeverity::Warning, 'runs out soon', null, Integration::LinkedIn));

    expect(fn () => $this->oauth->accessToken($connection))->toThrow(AdPlatformException::class, 'LinkedIn no longer accepts the sign-in of Priya (LinkedIn). Connect them again under Integrations → Ad platform accounts.');

    Http::assertNothingSent();
    expect($connection->fresh())->is_active->toBeFalse()->access_token->toBeNull()->access_token_expires_at->toBeNull()
        ->last_error->toBe("LinkedIn no longer accepts this sign-in ({$reason}). Connect the member again.")
        ->and(Alert::query()->where('key', $connection->expiringAlertKey())->sole()->status)->toBe(AlertStatus::Resolved)
        ->and(Alert::query()->where('key', $connection->invalidAlertKey())->sole())
        ->severity->toBe(AlertSeverity::Critical)
        ->title->toBe('LinkedIn no longer accepts a connected member')
        ->message->toBe('Priya (LinkedIn) must be connected again under Integrations → Ad platform accounts; LinkedIn spend read through them stops until then.')
        ->integration->toBe(Integration::LinkedIn)
        ->context->toBe(['ad_platform_connection_id' => $connection->id]);
})->with([
    'ran out a minute ago' => ['-1 minute', 'its access ran out on 2026-12-17'],
    'runs out within a minute' => ['+59 seconds', 'its access ran out on 2026-12-17'],
    'refused by LinkedIn earlier' => [null, 'LinkedIn refused its access token'],
]);

it('renews access with a refresh token, keeping the refresh token LinkedIn does not replace', function (array $answer, string $refreshToken) {
    Http::fake(['www.linkedin.com/oauth/v2/accessToken' => Http::response(['access_token' => 'AQV-renewed', 'expires_in' => 5184000, ...$answer])]);
    $connection = AdPlatformConnection::factory()->refreshable()->create(['access_token_expires_at' => now()->subMinute(), 'refresh_token' => 'AQX-current', 'last_error' => 'earlier problem']);

    expect($this->oauth->accessToken($connection))->toBe('AQV-renewed')
        ->and($connection->fresh())
        ->access_token->toBe('AQV-renewed')
        ->access_token_expires_at->toEqual(now()->addSeconds(5184000))
        ->refresh_token->toBe($refreshToken)
        ->last_error->toBeNull()
        ->is_active->toBeTrue();
    Http::assertSent(fn (Request $request): bool => $request->isForm()
        && $request['grant_type'] === 'refresh_token'
        && $request['refresh_token'] === 'AQX-current'
        && $request['client_id'] === '86fli0linkedin'
        && $request['client_secret'] === 'WPL_AP1.test-client-secret');
})->with([
    'the same refresh token' => [[], 'AQX-current'],
    'a new refresh token' => [['refresh_token' => 'AQX-new'], 'AQX-new'],
    'an empty refresh token' => [['refresh_token' => ''], 'AQX-current'],
]);

it('switches a member off when LinkedIn refuses the refresh token or it ran out', function (?int $status, string $error) {
    Http::fake(['www.linkedin.com/oauth/v2/accessToken' => Http::response(['error' => 'invalid_request', 'error_description' => 'The provided authorization grant or refresh token is invalid, expired or revoked.'], $status ?? 200)]);
    $connection = AdPlatformConnection::factory()->refreshable()->create(['name' => 'Priya', 'access_token_expires_at' => now()->subMinute(), 'refresh_token_expires_at' => $status === null ? now()->subMinute() : now()->addDays(30)]);

    expect(fn () => $this->oauth->accessToken($connection))->toThrow(AdPlatformException::class, 'LinkedIn no longer accepts the sign-in of Priya.');

    expect($connection->fresh())->is_active->toBeFalse()->refresh_token->toBeNull()->last_error->toBe($error);
    Http::assertSentCount($status === null ? 0 : 1);
})->with([
    'refused' => [400, 'LinkedIn no longer accepts this sign-in (invalid_request: The provided authorization grant or refresh token is invalid, expired or revoked.). Connect the member again.'],
    'unauthorised' => [401, 'LinkedIn no longer accepts this sign-in (invalid_request: The provided authorization grant or refresh token is invalid, expired or revoked.). Connect the member again.'],
    'the refresh token ran out' => [null, 'LinkedIn no longer accepts this sign-in (its access ran out on 2026-12-17). Connect the member again.'],
]);

it('keeps a member connected when LinkedIn cannot renew access now', function (Closure $answer, string $message) {
    Http::fake(['www.linkedin.com/oauth/v2/accessToken' => $answer]);
    $connection = AdPlatformConnection::factory()->refreshable()->create(['name' => 'Priya', 'access_token_expires_at' => now()->subMinute()]);

    try {
        $this->oauth->accessToken($connection);
        $this->fail('No exception');
    } catch (AdPlatformException $exception) {
        expect($exception->getMessage())->toBe($message)->and($exception->temporary)->toBeTrue();
    }

    expect($connection->fresh())->is_active->toBeTrue()->refresh_token->not->toBeNull();
})->with([
    'LinkedIn down' => [fn () => Http::response(null, 503), 'LinkedIn could not renew access for Priya: LinkedIn answered 503.'],
    'throttled' => [fn () => Http::response(['message' => 'Throttled', 'status' => 429], 429), 'LinkedIn could not renew access for Priya: Throttled'],
    'unreachable' => [fn () => throw new ConnectionException('timed out'), 'LinkedIn could not renew access for Priya: Could not reach LinkedIn: timed out'],
]);

it('says a member who was disconnected must be connected again, without calling LinkedIn', function (array $attributes) {
    Http::fake();
    $connection = AdPlatformConnection::factory()->create(['name' => 'Priya', ...$attributes]);

    expect(fn () => $this->oauth->accessToken($connection))->toThrow(AdPlatformException::class, 'The LinkedIn member Priya is disconnected. Connect them again under Integrations → Ad platform accounts.');

    Http::assertNothingSent();
})->with([
    'switched off' => [['is_active' => false]],
    'without a token' => [['access_token' => null]],
]);

it('marks a member LinkedIn still accepts as checked, and warns a week before access that cannot be renewed runs out', function () {
    answerLinkedInMember();
    $connection = AdPlatformConnection::factory()->create(['name' => 'Priya', 'access_token_expires_at' => CarbonImmutable::parse('2026-12-23 20:00', 'UTC'), 'last_error' => 'earlier problem']);

    expect($this->connections->check($connection))->toBeNull()
        ->and($connection->fresh())->checked_at->toEqual(now())->last_error->toBeNull()
        ->and(Alert::query()->sole())
        ->key->toBe($connection->expiringAlertKey())
        ->severity->toBe(AlertSeverity::Warning)
        ->title->toBe('LinkedIn access of Priya runs out soon')
        ->message->toBe('LinkedIn gives FLI access for a limited time. Connect Priya again under Integrations → Ad platform accounts before 24 Dec 2026, or spend read through them stops.')
        ->integration->toBe(Integration::LinkedIn)
        ->context->toBe(['ad_platform_connection_id' => $connection->id]);

    $connection->update(['access_token_expires_at' => now()->addDays(7)->addMinute()]);

    expect($this->connections->check($connection))->toBeNull()
        ->and(Alert::query()->sole()->status)->toBe(AlertStatus::Resolved);
});

it('does not warn about access FLI renews itself', function () {
    answerLinkedInMember();
    Http::fake(['www.linkedin.com/oauth/v2/accessToken' => Http::response(['access_token' => 'AQV-renewed', 'expires_in' => 86400])]);
    $connection = AdPlatformConnection::factory()->refreshable()->create(['access_token_expires_at' => now()->addMinutes(30)]);

    expect($this->connections->check($connection))->toBeNull()
        ->and(Alert::query()->where('status', AlertStatus::Open)->count())->toBe(0);
});

it('keeps what went wrong when LinkedIn does not accept a member', function (Closure $answer, string $problem, bool $active) {
    answerLinkedInMember($answer);
    $connection = AdPlatformConnection::factory()->create(['name' => 'Priya']);

    expect($this->connections->check($connection))->toBe($problem)
        ->and($connection->fresh())->is_active->toBe($active)->checked_at->toEqual(now());

    if ($active) {
        expect($connection->fresh()->last_error)->toBe($problem);
    }
})->with([
    'a revoked token' => [fn () => Http::response(['status' => 401, 'serviceErrorCode' => 65601, 'code' => 'REVOKED_ACCESS_TOKEN', 'message' => 'The token used in the request has been revoked by the user'], 401), 'LinkedIn no longer accepts the sign-in of Priya. Connect them again under Integrations → Ad platform accounts.', false],
    'no role on any ad account any more' => [fn () => Http::response(['elements' => []]), 'The LinkedIn member has no role on any ad account. Give them a role (Viewer is enough) in Campaign Manager, then connect again.', true],
    'LinkedIn down' => [fn () => Http::response(null, 500), 'LinkedIn did not say which member signed in: LinkedIn answered 500.', true],
]);

it('keeps the reason LinkedIn refused a member when the check switched them off', function () {
    answerLinkedInMember(fn () => Http::response(['status' => 401, 'code' => 'REVOKED_ACCESS_TOKEN', 'message' => 'The token used in the request has been revoked by the user'], 401));
    $connection = AdPlatformConnection::factory()->create();

    $this->connections->check($connection);

    expect($connection->fresh()->last_error)->toBe('LinkedIn no longer accepts this sign-in (The token used in the request has been revoked by the user). Connect the member again.')
        ->and(Alert::query()->where('key', $connection->invalidAlertKey())->sole()->severity)->toBe(AlertSeverity::Critical);
});

it('drops a member\'s tokens and clears their alerts when disconnected', function () {
    $connection = AdPlatformConnection::factory()->refreshable()->create(['last_error' => 'earlier problem']);
    TenantContext::run($this->organization, function () use ($connection): void {
        app(AlertManager::class)->raise($connection->invalidAlertKey(), AlertSeverity::Critical, 'refused', null, Integration::LinkedIn);
        app(AlertManager::class)->raise($connection->expiringAlertKey(), AlertSeverity::Warning, 'soon', null, Integration::LinkedIn);
    });

    $this->connections->disconnect($connection);

    expect($connection->fresh())->is_active->toBeFalse()->access_token->toBeNull()->access_token_expires_at->toBeNull()
        ->refresh_token->toBeNull()->refresh_token_expires_at->toBeNull()->last_error->toBeNull()
        ->and(Alert::query()->pluck('status')->unique()->all())->toBe([AlertStatus::Resolved]);
});

it('connects users only of the platforms FLI connects this way', function () {
    expect($this->connections->oauth(AdPlatform::LinkedIn))->toBeInstanceOf(LinkedInOAuth::class)
        ->and($this->connections->oauth(AdPlatform::Microsoft))->toBeInstanceOf(MicrosoftAdsOAuth::class)
        ->and(fn () => $this->connections->oauth(AdPlatform::Google))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->connections->oauth(AdPlatform::Meta))->toThrow(InvalidArgumentException::class);
});

it('checks every organization\'s connected members each day', function () {
    answerLinkedInMember(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer AQV-refused')
        ? Http::response(['status' => 401, 'message' => 'Invalid access token'], 401)
        : Http::response(jsonFixture('linkedin/ad_account_users')));
    answerMicrosoftUser();
    AdPlatformConnection::factory()->create(['name' => 'Priya']);
    AdPlatformConnection::factory()->microsoft()->create(['name' => 'Asha (Microsoft)']);
    AdPlatformConnection::factory()->inactive()->create(['name' => 'Old member']);
    $other = Organization::factory()->create(['name' => 'Bharat Ads']);
    $refused = TenantContext::run($other, fn () => AdPlatformConnection::factory()->create(['name' => 'Ravi', 'access_token' => 'AQV-refused']));

    $this->artisan('fynnhub:ad-platform-check')
        ->expectsOutputToContain($this->organization->name.': Priya accepted')
        ->expectsOutputToContain($this->organization->name.': Asha (Microsoft) accepted')
        ->expectsOutputToContain('Bharat Ads: Ravi LinkedIn no longer accepts the sign-in of Ravi.')
        ->doesntExpectOutputToContain('Old member')
        ->assertSuccessful();

    expect($refused->fresh()->is_active)->toBeFalse();
    Http::assertSentCount(3);
});

it('checks no member while FLI\'s app with their platform is not configured', function () {
    Http::fake();
    config(['fynnhub.linkedin_ads.client_id' => null, 'fynnhub.microsoft_ads.developer_token' => null]);
    AdPlatformConnection::factory()->create(['name' => 'Priya']);
    AdPlatformConnection::factory()->microsoft()->create(['name' => 'Asha']);

    $this->artisan('fynnhub:ad-platform-check')
        ->expectsOutputToContain('Priya not checked; FLI\'s LinkedIn app is not configured.')
        ->expectsOutputToContain('Asha not checked; FLI\'s Microsoft Advertising app is not configured.')
        ->assertSuccessful();

    Http::assertNothingSent();
});

it('renews a Microsoft Advertising user\'s access, keeping the refresh token Microsoft gives in place of the old one', function (array $answer, string $refreshToken) {
    Http::fake(['login.microsoftonline.com/common/oauth2/v2.0/token' => Http::response([...jsonFixture('microsoft/token'), 'access_token' => 'EwB-renewed', ...$answer])]);
    $connection = AdPlatformConnection::factory()->microsoft()->create(['access_token_expires_at' => now()->addSeconds(59), 'refresh_token' => 'M.C5-current', 'last_error' => 'earlier problem']);

    expect(app(MicrosoftAdsOAuth::class)->accessToken($connection))->toBe('EwB-renewed')
        ->and($connection->fresh())
        ->access_token->toBe('EwB-renewed')
        ->access_token_expires_at->toEqual(now()->addSeconds(3599))
        ->refresh_token->toBe($refreshToken)
        ->checked_at->toEqual(now())
        ->last_error->toBeNull()
        ->is_active->toBeTrue();
    Http::assertSent(fn (Request $request): bool => $request->isForm() && $request->data() === [
        'grant_type' => 'refresh_token',
        'refresh_token' => 'M.C5-current',
        'client_id' => '00000000-0000-0000-0000-00000000f11a',
        'client_secret' => 'fli~test~client~secret',
        'scope' => 'openid offline_access https://ads.microsoft.com/msads.manage',
    ]);
})->with([
    'a new refresh token' => [['refresh_token' => 'M.C5-rotated'], 'M.C5-rotated'],
    'no refresh token' => [['refresh_token' => null], 'M.C5-current'],
    'an empty refresh token' => [['refresh_token' => ''], 'M.C5-current'],
]);

it('uses a Microsoft Advertising user\'s access token while it lasts more than a minute', function () {
    Http::fake();
    $connection = AdPlatformConnection::factory()->microsoft()->create(['access_token' => 'EwB-current', 'access_token_expires_at' => now()->addSeconds(61)]);

    expect(app(MicrosoftAdsOAuth::class)->accessToken($connection))->toBe('EwB-current');

    Http::assertNothingSent();
});

it('switches a Microsoft Advertising user off with a critical alert when Microsoft refuses their refresh token', function (string $error, string $description, string $reason) {
    Http::fake(['login.microsoftonline.com/*' => Http::response(['error' => $error, 'error_description' => $description, 'error_codes' => [70008]], 400)]);
    $connection = AdPlatformConnection::factory()->microsoft()->create(['name' => 'Asha', 'access_token_expires_at' => now()->subMinute()]);

    expect(fn () => app(MicrosoftAdsOAuth::class)->accessToken($connection))->toThrow(AdPlatformException::class, 'Microsoft no longer accepts the sign-in of Asha. Connect them again under Integrations → Ad platform accounts.');

    expect($connection->fresh())->is_active->toBeFalse()->access_token->toBeNull()->refresh_token->toBeNull()->access_token_expires_at->toBeNull()
        ->last_error->toBe("Microsoft no longer accepts this sign-in ({$reason}). Connect the user again.")
        ->and(Alert::query()->where('key', $connection->invalidAlertKey())->sole())
        ->severity->toBe(AlertSeverity::Critical)
        ->title->toBe('Microsoft no longer accepts a connected Microsoft Advertising user')
        ->message->toBe('Asha must be connected again under Integrations → Ad platform accounts; Microsoft Advertising spend read through them stops until then.')
        ->integration->toBe(Integration::Microsoft)
        ->context->toBe(['ad_platform_connection_id' => $connection->id]);
})->with([
    'a refresh token that ran out' => ['invalid_grant', "AADSTS70008: The provided authorization code or refresh token has expired due to inactivity.\r\nTrace ID: 0f1e\r\nCorrelation ID: 4b5a", 'invalid_grant: AADSTS70008: The provided authorization code or refresh token has expired due to inactivity.'],
    'the user must sign in again' => ['interaction_required', 'AADSTS50076: Due to a configuration change made by your administrator, you must use multi-factor authentication.', 'interaction_required: AADSTS50076: Due to a configuration change made by your administrator, you must use multi-factor authentication.'],
]);

it('switches a Microsoft Advertising user off when access ran out without a refresh token, without calling Microsoft', function () {
    Http::fake();
    $connection = AdPlatformConnection::factory()->microsoft()->create(['name' => 'Asha', 'access_token_expires_at' => now()->subMinute(), 'refresh_token' => null]);

    expect(fn () => app(MicrosoftAdsOAuth::class)->accessToken($connection))->toThrow(AdPlatformException::class, 'Microsoft no longer accepts the sign-in of Asha.');

    Http::assertNothingSent();
    expect($connection->fresh())->is_active->toBeFalse()->last_error->toBe('Microsoft no longer accepts this sign-in (no refresh token). Connect the user again.');
});

it('keeps a Microsoft Advertising user connected when Microsoft refuses FLI\'s own app or cannot renew access now', function (Closure $answer, string $message, bool $temporary) {
    Http::fake(['login.microsoftonline.com/*' => $answer]);
    $connection = AdPlatformConnection::factory()->microsoft()->create(['name' => 'Asha', 'access_token_expires_at' => now()->subMinute(), 'refresh_token' => 'M.C5-current']);

    try {
        app(MicrosoftAdsOAuth::class)->accessToken($connection);
        $this->fail('No exception');
    } catch (AdPlatformException $exception) {
        expect($exception->getMessage())->toBe($message)->and($exception->temporary)->toBe($temporary);
    }

    expect($connection->fresh())->is_active->toBeTrue()->refresh_token->toBe('M.C5-current')
        ->and(Alert::query()->count())->toBe(0);
})->with([
    'a client secret that ran out' => [fn () => Http::response(['error' => 'invalid_client', 'error_description' => 'AADSTS7000222: The provided client secret keys for app are expired.'], 401), 'Microsoft could not renew access for Asha: invalid_client: AADSTS7000222: The provided client secret keys for app are expired.', false],
    'a wrong client secret' => [fn () => Http::response(['error' => 'invalid_client', 'error_description' => 'AADSTS7000215: Invalid client secret provided.'], 400), 'Microsoft could not renew access for Asha: invalid_client: AADSTS7000215: Invalid client secret provided.', false],
    'an error without a description' => [fn () => Http::response(['error' => 'unauthorized_client'], 400), 'Microsoft could not renew access for Asha: unauthorized_client', false],
    'Microsoft down' => [fn () => Http::response(null, 503), 'Microsoft could not renew access for Asha: Microsoft answered 503.', true],
    'throttled' => [fn () => Http::response(['error' => 'temporarily_unavailable'], 429), 'Microsoft could not renew access for Asha: temporarily_unavailable', true],
    'unreachable' => [fn () => throw new ConnectionException('timed out'), 'Microsoft could not renew access for Asha: Could not reach Microsoft: timed out', true],
]);

it('says a Microsoft Advertising user who was disconnected must be connected again, without calling Microsoft', function (array $attributes) {
    Http::fake();
    $connection = AdPlatformConnection::factory()->microsoft()->create(['name' => 'Asha', ...$attributes]);

    expect(fn () => app(MicrosoftAdsOAuth::class)->accessToken($connection))->toThrow(AdPlatformException::class, 'The Microsoft Advertising user Asha is disconnected. Connect them again under Integrations → Ad platform accounts.');

    Http::assertNothingSent();
})->with([
    'switched off' => [['is_active' => false]],
    'without a token' => [['access_token' => null]],
]);

it('marks a Microsoft Advertising user Microsoft still accepts as checked, without warning about access FLI renews', function () {
    answerMicrosoftUser();
    $connection = AdPlatformConnection::factory()->microsoft()->create(['access_token' => 'EwB-current', 'last_error' => 'earlier problem']);

    expect($this->connections->check($connection))->toBeNull()
        ->and($connection->fresh())->checked_at->toEqual(now())->last_error->toBeNull()
        ->and(Alert::query()->count())->toBe(0);
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer EwB-current') && $request->hasHeader('DeveloperToken', 'FLI0DEV0TOKEN'));
});

it('keeps what went wrong when Microsoft Advertising does not accept a user', function (Closure $answer, string $problem) {
    answerMicrosoftUser($answer);
    $connection = AdPlatformConnection::factory()->microsoft()->create(['name' => 'Asha']);

    expect($this->connections->check($connection))->toBe($problem)
        ->and($connection->fresh())->is_active->toBeTrue()->checked_at->toEqual(now())->last_error->toBe($problem);
})->with([
    'a sign-in it refuses' => [fn () => Http::response(jsonFixture('microsoft/fault', ['CODE' => '105', 'ERROR_CODE' => 'InvalidCredentials', 'MESSAGE' => 'Authentication failed.']), 400), 'Microsoft Advertising did not say which user signed in: 105 InvalidCredentials: Authentication failed.'],
    'Microsoft Advertising down' => [fn () => Http::response(null, 500), 'Microsoft Advertising did not say which user signed in: Microsoft Advertising answered 500.'],
]);

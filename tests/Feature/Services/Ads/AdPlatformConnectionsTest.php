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
        ->and(fn () => $this->connections->oauth(AdPlatform::Meta))->toThrow(InvalidArgumentException::class);
});

it('checks every organization\'s connected members each day', function () {
    answerLinkedInMember(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer AQV-refused')
        ? Http::response(['status' => 401, 'message' => 'Invalid access token'], 401)
        : Http::response(jsonFixture('linkedin/ad_account_users')));
    AdPlatformConnection::factory()->create(['name' => 'Priya']);
    AdPlatformConnection::factory()->inactive()->create(['name' => 'Old member']);
    $other = Organization::factory()->create(['name' => 'Bharat Ads']);
    $refused = TenantContext::run($other, fn () => AdPlatformConnection::factory()->create(['name' => 'Ravi', 'access_token' => 'AQV-refused']));

    $this->artisan('fynnhub:ad-platform-check')
        ->expectsOutputToContain($this->organization->name.': Priya accepted')
        ->expectsOutputToContain('Bharat Ads: Ravi LinkedIn no longer accepts the sign-in of Ravi.')
        ->doesntExpectOutputToContain('Old member')
        ->assertSuccessful();

    expect($refused->fresh()->is_active)->toBeFalse();
    Http::assertSentCount(2);
});

it('checks no member while FLI\'s LinkedIn app is not configured', function () {
    Http::fake();
    config(['fynnhub.linkedin_ads.client_id' => null]);
    AdPlatformConnection::factory()->create(['name' => 'Priya']);

    $this->artisan('fynnhub:ad-platform-check')
        ->expectsOutputToContain('Priya not checked; FLI\'s LinkedIn app is not configured.')
        ->assertSuccessful();

    Http::assertNothingSent();
});

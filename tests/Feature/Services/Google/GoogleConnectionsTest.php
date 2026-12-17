<?php

use App\Enums\AlertSeverity;
use App\Enums\AlertStatus;
use App\Enums\Integration;
use App\Models\Alert;
use App\Models\GoogleConnection;
use App\Models\HttpCallLog;
use App\Models\Organization;
use App\Models\User;
use App\Services\Google\GoogleConnections;
use App\Services\Google\GoogleOAuth;
use App\Services\Google\GoogleOAuthException;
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
        'fynnhub.google.client_id' => '1234567890-fli.apps.googleusercontent.com',
        'fynnhub.google.client_secret' => 'GOCSPX-test-client-secret',
    ]);
});

/**
 * Google's answer when it renews an access token.
 *
 * @return array<string, mixed>
 */
function googleRefreshes(string $token = 'ya29.renewed-token'): array
{
    return ['access_token' => $token, 'expires_in' => 3599, 'scope' => GoogleConnection::DataManagerScope, 'token_type' => 'Bearer'];
}

it('uses the access token it has while it is valid for more than a minute', function () {
    $connection = GoogleConnection::factory()->create(['access_token' => 'ya29.current', 'access_token_expires_at' => now()->addMinutes(2)]);
    Http::fake();

    expect(app(GoogleOAuth::class)->accessToken($connection))->toBe('ya29.current');
    Http::assertNothingSent();
});

it('gives an access token only for access the account has given FLI, without asking Google otherwise', function () {
    $connection = GoogleConnection::factory()->onlyFor(GoogleConnection::SearchConsoleScope)->create(['google_email' => 'seo@gmail.com', 'access_token' => 'ya29.current']);
    Http::fake();

    expect(app(GoogleOAuth::class)->accessToken($connection, GoogleConnection::SearchConsoleScope))->toBe('ya29.current')
        ->and(fn () => app(GoogleOAuth::class)->accessToken($connection, GoogleConnection::AnalyticsScope))
        ->toThrow(GoogleOAuthException::class, 'The Google account seo@gmail.com has not given FLI access to Google Analytics. Connect it again under Integrations → Google accounts and leave that box ticked.');
    Http::assertNothingSent();
});

it('renews an access token that has run out or is about to, from the refresh token', function (int $secondsLeft) {
    $connection = GoogleConnection::factory()->create(['refresh_token' => '1//0g-refresh', 'access_token_expires_at' => now()->addSeconds($secondsLeft), 'last_error' => 'Google could not renew access for now.']);
    Http::fake(['oauth2.googleapis.com/token' => Http::response(googleRefreshes())]);

    expect(app(GoogleOAuth::class)->accessToken($connection))->toBe('ya29.renewed-token');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://oauth2.googleapis.com/token'
        && $request['grant_type'] === 'refresh_token'
        && $request['refresh_token'] === '1//0g-refresh'
        && $request['client_id'] === '1234567890-fli.apps.googleusercontent.com'
        && $request['client_secret'] === 'GOCSPX-test-client-secret');
    expect($connection->fresh())
        ->access_token->toBe('ya29.renewed-token')
        ->access_token_expires_at->toEqual(now()->addSeconds(3599))
        ->checked_at->toEqual(now())
        ->last_error->toBeNull()
        ->and(HttpCallLog::query()->sole())
        ->integration->toBe(Integration::Google)
        ->operation->toBe('oauth_refresh');
})->with([
    'run out' => [-10],
    'running out within a minute' => [59],
]);

it('switches the account off and raises a critical alert when Google no longer accepts its refresh token', function () {
    $connection = GoogleConnection::factory()->expired()->create(['google_email' => 'agency.ads@gmail.com']);
    Http::fake(['oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant', 'error_description' => 'Token has been expired or revoked.'], 400)]);

    expect(fn () => app(GoogleOAuth::class)->accessToken($connection))
        ->toThrow(GoogleOAuthException::class, 'Google no longer accepts the sign-in of agency.ads@gmail.com. Connect it again under Integrations → Google accounts.');

    expect($connection->fresh())
        ->is_active->toBeFalse()
        ->refresh_token->toBeNull()
        ->access_token->toBeNull()
        ->last_error->toBe('Google no longer accepts this sign-in (invalid_grant: Token has been expired or revoked.). Connect the account again.')
        ->and(Alert::query()->where('key', 'google.token_invalid.'.$connection->id)->sole())
        ->severity->toBe(AlertSeverity::Critical)
        ->integration->toBe(Integration::Google);
});

it('keeps the account when Google cannot renew access for now', function (Closure $answer) {
    $connection = GoogleConnection::factory()->expired()->create();
    Http::fake(['oauth2.googleapis.com/token' => $answer]);

    try {
        app(GoogleOAuth::class)->accessToken($connection);
        $this->fail('Expected Google to refuse.');
    } catch (GoogleOAuthException $exception) {
        expect($exception->temporary)->toBeTrue();
    }

    expect($connection->fresh()->is_active)->toBeTrue()
        ->and(Alert::query()->count())->toBe(0);
})->with([
    'a server error' => [fn () => Http::response(['error' => 'internal_failure'], 503)],
    'too many requests' => [fn () => Http::response(['error' => 'rate_limit_exceeded'], 429)],
    'unreachable' => [fn () => throw new ConnectionException('Connection timed out')],
]);

it('notes what the check found when Google cannot renew access for now, keeping the account', function () {
    $connection = GoogleConnection::factory()->create(['google_email' => 'agency.ads@gmail.com']);
    Http::fake(['oauth2.googleapis.com/token' => Http::response(['error' => 'internal_failure'], 503)]);

    $problem = app(GoogleConnections::class)->check($connection);

    expect($problem)->toBe('Google could not renew access for agency.ads@gmail.com: internal_failure')
        ->and($connection->fresh())
        ->is_active->toBeTrue()
        ->last_error->toBe($problem)
        ->checked_at->toEqual(now());
});

it('refuses to use a disconnected account or one without access to anything FLI uses', function (array $attributes, string $message) {
    $connection = GoogleConnection::factory()->create(['google_email' => 'ops@agency.example', ...$attributes]);
    Http::fake();

    expect(fn () => app(GoogleOAuth::class)->accessToken($connection))->toThrow(GoogleOAuthException::class, $message);
    Http::assertNothingSent();
})->with([
    'disconnected' => [['is_active' => false], 'The Google account ops@agency.example is disconnected. Connect it again under Integrations → Google accounts.'],
    'without a refresh token' => [['refresh_token' => null], 'The Google account ops@agency.example is disconnected. Connect it again under Integrations → Google accounts.'],
    'without any access FLI uses' => [['scopes' => ['openid']], 'The Google account ops@agency.example has not given FLI access to anything it uses. Connect it again under Integrations → Google accounts and leave the boxes ticked.'],
]);

it('asks Google to forget FLI\'s access when an account is disconnected, and drops the tokens', function (Closure $answer, bool $confirmed) {
    $connection = GoogleConnection::factory()->create(['refresh_token' => '1//0g-refresh']);
    app(AlertManager::class)->raise('google.token_invalid.'.$connection->id, AlertSeverity::Critical, 'Google no longer accepts a connected account', null, Integration::Google);
    Http::fake(['oauth2.googleapis.com/revoke' => $answer]);

    expect(app(GoogleConnections::class)->disconnect($connection))->toBe($confirmed);

    // A request that never reached Google is not recorded by the fake.
    if ($confirmed) {
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://oauth2.googleapis.com/revoke' && $request['token'] === '1//0g-refresh');
    }
    expect($connection->fresh())
        ->is_active->toBeFalse()
        ->refresh_token->toBeNull()
        ->access_token->toBeNull()
        ->and(Alert::query()->sole()->status)->toBe(AlertStatus::Resolved);
})->with([
    'confirmed' => [fn () => Http::response(null, 200), true],
    'already forgotten' => [fn () => Http::response(['error' => 'invalid_token'], 400), true],
    'Google unreachable' => [fn () => throw new ConnectionException('Connection timed out'), false],
]);

it('checks every connected account each day, flagging one Google stopped accepting', function () {
    $working = GoogleConnection::factory()->create(['google_email' => 'works@gmail.com', 'refresh_token' => 'good']);
    $revoked = GoogleConnection::factory()->create(['google_email' => 'revoked@gmail.com', 'refresh_token' => 'revoked']);
    $off = GoogleConnection::factory()->inactive()->create(['google_email' => 'off@gmail.com']);
    $other = Organization::factory()->create();
    $elsewhere = TenantContext::run($other, fn (): GoogleConnection => GoogleConnection::factory()->create(['refresh_token' => 'elsewhere']));
    Http::fake(['oauth2.googleapis.com/token' => fn (Request $request) => $request['refresh_token'] === 'revoked'
        ? Http::response(['error' => 'invalid_grant'], 400)
        : Http::response(googleRefreshes())]);

    $this->artisan('fynnhub:google-check')
        ->expectsOutputToContain('works@gmail.com accepted')
        ->expectsOutputToContain('revoked@gmail.com Google no longer accepts the sign-in of revoked@gmail.com')
        ->doesntExpectOutputToContain('off@gmail.com')
        ->assertSuccessful();

    Http::assertSentCount(3);
    expect($working->fresh())->is_active->toBeTrue()->checked_at->not->toBeNull()
        ->and($revoked->fresh()->is_active)->toBeFalse()
        ->and($off->fresh()->checked_at)->toBeNull()
        ->and(TenantContext::run($other, fn () => $elsewhere->fresh()->access_token))->toBe('ya29.renewed-token');
});

it('checks nothing while FLI\'s Google client is not configured', function () {
    config(['fynnhub.google.client_id' => null]);
    GoogleConnection::factory()->create();
    Http::fake();

    $this->artisan('fynnhub:google-check')->assertSuccessful();

    Http::assertNothingSent();
});

it('clears the alert once the account is connected again', function () {
    $connection = GoogleConnection::factory()->expired()->create(['google_subject' => '112233445566778899000']);
    Http::fake(['oauth2.googleapis.com/token' => Http::sequence()
        ->push(['error' => 'invalid_grant'], 400)
        ->push(['access_token' => 'ya29.new', 'expires_in' => 3599, 'refresh_token' => '1//0g-new', 'scope' => 'openid '.GoogleConnection::DataManagerScope, 'id_token' => googleIdTokenFor('112233445566778899000')])]);
    rescue(fn () => app(GoogleOAuth::class)->accessToken($connection), report: false);

    app(GoogleConnections::class)->complete('4/0Ab-code', User::factory()->create());

    expect(Alert::query()->sole()->status)->toBe(AlertStatus::Resolved)
        ->and($connection->fresh())->is_active->toBeTrue()->refresh_token->toBe('1//0g-new');
});

/**
 * An ID token naming the Google account (the signature is not read).
 */
function googleIdTokenFor(string $subject): string
{
    $part = fn (array $data): string => rtrim(strtr(base64_encode((string) json_encode($data)), '+/', '-_'), '=');

    return $part(['alg' => 'RS256']).'.'.$part(['sub' => $subject, 'email' => 'agency.ads@gmail.com']).'.c2ln';
}

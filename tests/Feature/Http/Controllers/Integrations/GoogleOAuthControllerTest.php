<?php

use App\Enums\AlertSeverity;
use App\Enums\AlertStatus;
use App\Enums\Integration;
use App\Enums\OrganizationStatus;
use App\Enums\UserRole;
use App\Models\Alert;
use App\Models\AuditLog;
use App\Models\GoogleConnection;
use App\Models\Organization;
use App\Models\User;
use App\Services\Monitoring\AlertManager;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    $this->travelTo(CarbonImmutable::parse('2026-12-17 11:00', 'Asia/Kolkata'));
    config([
        'app.url' => 'https://fli.example.com',
        'fynnhub.google.client_id' => '1234567890-fli.apps.googleusercontent.com',
        'fynnhub.google.client_secret' => 'GOCSPX-test-client-secret',
    ]);
    URL::forceRootUrl('https://fli.example.com');
    URL::forceScheme('https');
    $this->admin = User::factory()->role(UserRole::IntegrationAdmin)->create();
});

/**
 * An ID token as Google's token endpoint returns it (the signature is not
 * read).
 */
function googleIdToken(string $subject = '112233445566778899000', string $email = 'agency.ads@gmail.com'): string
{
    $part = fn (array $data): string => rtrim(strtr(base64_encode((string) json_encode($data)), '+/', '-_'), '=');

    return $part(['alg' => 'RS256', 'kid' => 'test']).'.'.$part(['iss' => 'https://accounts.google.com', 'sub' => $subject, 'email' => $email, 'email_verified' => true]).'.c2lnbmF0dXJl';
}

/**
 * Google's token answer to a code.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function googleTokens(array $overrides = []): array
{
    return [
        'access_token' => 'ya29.a0-access-token',
        'expires_in' => 3599,
        'refresh_token' => '1//0g-refresh-token',
        'scope' => 'openid https://www.googleapis.com/auth/userinfo.email https://www.googleapis.com/auth/datamanager',
        'token_type' => 'Bearer',
        'id_token' => googleIdToken(),
        ...$overrides,
    ];
}

/**
 * Start connecting as the member and return the state Google is given.
 */
function startGoogleSignIn(User $user, Organization $organization): string
{
    $response = test()->actingAs($user)->get(route('google.connect', ['organization' => $organization->slug]));
    $response->assertRedirect();
    parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);

    return (string) $query['state'];
}

it('sends a member who manages integrations to Google\'s consent screen for lasting access', function () {
    $response = $this->actingAs($this->admin)->get(route('google.connect', ['organization' => $this->organization->slug]));

    $location = (string) $response->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
    expect(strtok($location, '?'))->toBe('https://accounts.google.com/o/oauth2/v2/auth')
        ->and($query)->toMatchArray([
            'client_id' => '1234567890-fli.apps.googleusercontent.com',
            'redirect_uri' => 'https://fli.example.com/oauth/google/callback',
            'response_type' => 'code',
            'scope' => 'openid email https://www.googleapis.com/auth/datamanager https://www.googleapis.com/auth/analytics.readonly https://www.googleapis.com/auth/webmasters.readonly https://www.googleapis.com/auth/business.manage https://www.googleapis.com/auth/adwords',
            'access_type' => 'offline',
            'prompt' => 'consent',
        ])
        ->and($query['state'])->toHaveLength(40)
        ->and(session('google_oauth'))->toMatchArray(['state' => $query['state'], 'organization_id' => $this->organization->id, 'user_id' => $this->admin->id]);
});

it('lets only members who manage integrations of that organization start connecting', function (Closure $member) {
    $this->actingAs($member())->get(route('google.connect', ['organization' => $this->organization->slug]))->assertForbidden();
})->with([
    'an account manager' => [fn (): User => User::factory()->role(UserRole::AccountManager)->create()],
    'a member of another organization' => [fn (): User => User::factory()->role(UserRole::IntegrationAdmin, Organization::factory()->create())->create()],
]);

it('sends a visitor who is not signed in to the sign-in page', function () {
    $this->get(route('google.connect', ['organization' => $this->organization->slug]))->assertRedirect(route('filament.admin.auth.login'));
});

it('says so when FLI\'s Google client is not configured', function () {
    config(['fynnhub.google.client_secret' => null]);

    $this->actingAs($this->admin)->get(route('google.connect', ['organization' => $this->organization->slug]))
        ->assertRedirect('https://fli.example.com/admin/'.$this->organization->slug.'/google-connections');

    expect(session('google_oauth'))->toBeNull();
});

it('saves the Google account Google signed in, with its tokens encrypted', function () {
    Http::fake(['oauth2.googleapis.com/token' => Http::response(googleTokens())]);
    $state = startGoogleSignIn($this->admin, $this->organization);

    $this->get(route('google.callback', ['state' => $state, 'code' => '4/0Ab-code']))
        ->assertRedirect('https://fli.example.com/admin/'.$this->organization->slug.'/google-connections');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://oauth2.googleapis.com/token'
        && $request['grant_type'] === 'authorization_code'
        && $request['code'] === '4/0Ab-code'
        && $request['redirect_uri'] === 'https://fli.example.com/oauth/google/callback'
        && $request['client_id'] === '1234567890-fli.apps.googleusercontent.com'
        && $request['client_secret'] === 'GOCSPX-test-client-secret');
    expect(GoogleConnection::query()->sole())
        ->google_subject->toBe('112233445566778899000')
        ->google_email->toBe('agency.ads@gmail.com')
        ->refresh_token->toBe('1//0g-refresh-token')
        ->access_token->toBe('ya29.a0-access-token')
        ->access_token_expires_at->toEqual(now()->addSeconds(3599))
        ->is_active->toBeTrue()
        ->connected_by_user_id->toBe($this->admin->id)
        ->hasScope(GoogleConnection::DataManagerScope)->toBeTrue()
        ->and(DB::table('google_connections')->value('refresh_token'))->not->toContain('1//0g-refresh-token')
        ->and(DB::table('google_connections')->value('google_email'))->not->toContain('agency.ads')
        ->and(session('google_oauth'))->toBeNull();
});

it('refuses a callback whose state did not start here, and saves nothing', function (Closure $tamper) {
    Http::fake();
    $state = startGoogleSignIn($this->admin, $this->organization);
    [$user, $query] = $tamper($state, $this->admin);

    $this->actingAs($user)->get(route('google.callback', $query))->assertForbidden();

    Http::assertNothingSent();
    expect(GoogleConnection::query()->count())->toBe(0);
})->with([
    'another state' => [fn (string $state, User $admin): array => [$admin, ['state' => str_repeat('x', 40), 'code' => 'code']]],
    'no state' => [fn (string $state, User $admin): array => [$admin, ['code' => 'code']]],
    'another member\'s session' => [fn (string $state, User $admin): array => [User::factory()->role(UserRole::IntegrationAdmin)->create(), ['state' => $state, 'code' => 'code']]],
]);

it('refuses a state used once already', function () {
    Http::fake(['oauth2.googleapis.com/token' => Http::response(googleTokens())]);
    $state = startGoogleSignIn($this->admin, $this->organization);
    $this->get(route('google.callback', ['state' => $state, 'code' => 'first']))->assertRedirect();

    $this->get(route('google.callback', ['state' => $state, 'code' => 'second']))->assertForbidden();

    Http::assertSentCount(1);
});

it('refuses a member who lost the permission while on Google\'s screen', function () {
    Http::fake();
    $state = startGoogleSignIn($this->admin, $this->organization);
    $this->admin->membershipIn($this->organization)->update(['role' => UserRole::AccountManager]);

    $this->get(route('google.callback', ['state' => $state, 'code' => 'code']))->assertForbidden();

    Http::assertNothingSent();
});

it('saves nothing when the member refused, took too long, or Google withheld access, and says why', function (Closure $answer, ?int $minutesLater, array $query, string $told) {
    Http::fake(['oauth2.googleapis.com/token' => $answer]);
    $state = startGoogleSignIn($this->admin, $this->organization);
    $this->travel($minutesLater ?? 1)->minutes();

    $this->get(route('google.callback', ['state' => $state, ...$query]))->assertRedirect();

    expect(GoogleConnection::query()->count())->toBe(0);
    Notification::assertNotified(Notification::make()->title('Google account not connected')->body($told)->danger());
})->with([
    'refused on the consent screen' => [fn () => Http::response(googleTokens()), null, ['error' => 'access_denied'], 'Google\'s consent screen was closed or access was refused.'],
    'after 16 minutes' => [fn () => Http::response(googleTokens()), 16, ['code' => 'code'], 'The sign-in took more than 15 minutes. Start again.'],
    'without any box ticked' => [fn () => Http::response(googleTokens(['scope' => 'openid https://www.googleapis.com/auth/userinfo.email'])), null, ['code' => 'code'], 'Google did not give FLI access to anything it uses (Google Ads conversions, Google Analytics, Search Console, Google Business Profile or Google Ads spend). Connect again and leave the boxes ticked on Google\'s consent screen.'],
    'without a refresh token' => [fn () => Http::response(googleTokens(['refresh_token' => null])), null, ['code' => 'code'], 'Google did not give FLI lasting access to the account. Remove FLI under the account\'s third-party access at myaccount.google.com, then connect again.'],
    'without saying which account' => [fn () => Http::response(googleTokens(['id_token' => 'not-a-token'])), null, ['code' => 'code'], 'Google did not say which account was signed in. Connect again.'],
    'with an account ID Google does not use' => [fn () => Http::response(googleTokens(['id_token' => googleIdToken('../112233')])), null, ['code' => 'code'], 'Google did not say which account was signed in. Connect again.'],
    'an error sent along with a code' => [fn () => Http::response(googleTokens()), null, ['error' => 'access_denied', 'code' => 'code'], 'Google\'s consent screen was closed or access was refused.'],
    'a code Google refuses' => [fn () => Http::response(['error' => 'invalid_grant', 'error_description' => 'Bad Request'], 400), null, ['code' => 'code'], 'Google did not connect the account: invalid_grant: Bad Request'],
]);

it('saves an account that gave only some of the access, for what it allows', function () {
    Http::fake(['oauth2.googleapis.com/token' => Http::response(googleTokens(['scope' => 'openid https://www.googleapis.com/auth/userinfo.email https://www.googleapis.com/auth/webmasters.readonly']))]);
    $state = startGoogleSignIn($this->admin, $this->organization);

    $this->get(route('google.callback', ['state' => $state, 'code' => 'code']))->assertRedirect();

    expect(GoogleConnection::query()->sole())
        ->uses()->toBe(['Search Console'])
        ->isUsable(GoogleConnection::SearchConsoleScope)->toBeTrue()
        ->isUsable(GoogleConnection::DataManagerScope)->toBeFalse()
        ->isUsable(GoogleConnection::AnalyticsScope)->toBeFalse();
});

it('saves the account to the organization the sign-in started from, for a member of several', function () {
    $other = Organization::factory()->create();
    $member = User::factory()->role(UserRole::IntegrationAdmin)->role(UserRole::IntegrationAdmin, $other)->create();
    Http::fake(['oauth2.googleapis.com/token' => Http::response(googleTokens())]);
    $state = startGoogleSignIn($member, $other);

    $this->get(route('google.callback', ['state' => $state, 'code' => 'code']))
        ->assertRedirect('https://fli.example.com/admin/'.$other->slug.'/google-connections');

    expect(GoogleConnection::query()->withoutGlobalScopes()->sole()->organization_id)->toBe($other->id);
});

it('lets nobody connect a Google account to a suspended organization', function () {
    Http::fake();
    $state = startGoogleSignIn($this->admin, $this->organization);
    $this->organization->update(['status' => OrganizationStatus::Suspended, 'suspended_at' => now()]);

    $this->get(route('google.callback', ['state' => $state, 'code' => 'code']))->assertForbidden();
    $this->get(route('google.connect', ['organization' => $this->organization->slug]))->assertForbidden();

    Http::assertNothingSent();
    expect(GoogleConnection::query()->count())->toBe(0);
});

it('updates the same Google account when it is connected again, and clears its alert', function () {
    $connection = GoogleConnection::factory()->inactive()->create(['google_subject' => '112233445566778899000', 'last_error' => 'Google no longer accepts this sign-in (invalid_grant). Connect the account again.']);
    app(AlertManager::class)->raise('google.token_invalid.'.$connection->id, AlertSeverity::Critical, 'Google no longer accepts a connected account', null, Integration::Google);
    Http::fake(['oauth2.googleapis.com/token' => Http::response(googleTokens())]);
    $state = startGoogleSignIn($this->admin, $this->organization);

    $this->get(route('google.callback', ['state' => $state, 'code' => 'code']))->assertRedirect();

    expect(GoogleConnection::query()->sole())
        ->id->toBe($connection->id)
        ->is_active->toBeTrue()
        ->refresh_token->toBe('1//0g-refresh-token')
        ->access_token->toBe('ya29.a0-access-token')
        ->last_error->toBeNull()
        ->and(Alert::query()->sole()->status)->toBe(AlertStatus::Resolved);
});

it('keeps the refresh token of an account still connected when Google sends no new one', function () {
    $connection = GoogleConnection::factory()->create(['google_subject' => '112233445566778899000', 'refresh_token' => 'old-refresh-token']);
    Http::fake(['oauth2.googleapis.com/token' => Http::response(googleTokens(['refresh_token' => null]))]);
    $state = startGoogleSignIn($this->admin, $this->organization);

    $this->get(route('google.callback', ['state' => $state, 'code' => 'code']))->assertRedirect();

    expect($connection->fresh())->refresh_token->toBe('old-refresh-token')->access_token->toBe('ya29.a0-access-token');
});

it('does not bring back an account Google stopped accepting unless Google sends a new refresh token', function () {
    $connection = GoogleConnection::factory()->inactive()->create(['google_subject' => '112233445566778899000']);
    Http::fake(['oauth2.googleapis.com/token' => Http::response(googleTokens(['refresh_token' => null]))]);
    $state = startGoogleSignIn($this->admin, $this->organization);

    $this->get(route('google.callback', ['state' => $state, 'code' => 'code']))->assertRedirect();

    expect($connection->fresh())->is_active->toBeFalse()->refresh_token->toBeNull();
});

it('holds a member to the organization\'s security rules when they start connecting and when Google sends them back', function () {
    Http::fake(['oauth2.googleapis.com/token' => Http::response(googleTokens())]);
    $state = startGoogleSignIn($this->admin, $this->organization);
    $this->organization->update(['settings' => ['security' => ['require_two_factor' => true]]]);

    $this->get(route('google.callback', ['state' => $state, 'code' => '4/0Ab-code']))->assertRedirect(route('filament.admin.auth.profile'));
    $this->get(route('google.connect', ['organization' => $this->organization->slug]))->assertRedirect(route('filament.admin.auth.profile'));

    Http::assertNothingSent();
    expect(GoogleConnection::query()->count())->toBe(0);
});

it('records in the organization\'s audit log that a sign-in too old was ended', function () {
    $this->organization->update(['settings' => ['security' => ['session_hours' => 8]]]);
    TenantContext::forget();

    $this->actingAs($this->admin)->get(route('google.connect', ['organization' => $this->organization->slug]))->assertRedirect(route('filament.admin.auth.login'));

    expect(AuditLog::query()->where('action', 'auth.session_expired')->sole()->organization_id)->toBe($this->organization->id);
});

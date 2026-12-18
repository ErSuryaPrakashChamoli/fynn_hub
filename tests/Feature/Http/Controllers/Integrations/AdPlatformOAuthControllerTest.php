<?php

use App\Enums\AdPlatform;
use App\Enums\AlertSeverity;
use App\Enums\AlertStatus;
use App\Enums\Integration;
use App\Enums\OrganizationStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Integrations\AdPlatformOAuthController;
use App\Models\AdPlatformConnection;
use App\Models\Alert;
use App\Models\HttpCallLog;
use App\Models\Organization;
use App\Models\User;
use App\Services\Ads\AdPlatformConnections;
use App\Services\Monitoring\AlertManager;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    $this->travelTo(CarbonImmutable::parse('2026-12-17 11:00', 'Asia/Kolkata'));
    config([
        'app.url' => 'https://fli.example.com',
        'fynnhub.linkedin_ads.client_id' => '86fli0linkedin',
        'fynnhub.linkedin_ads.client_secret' => 'WPL_AP1.test-client-secret',
    ]);
    URL::forceRootUrl('https://fli.example.com');
    URL::forceScheme('https');
    $this->admin = User::factory()->role(UserRole::IntegrationAdmin)->create();
});

/**
 * LinkedIn answers the code and the member lookup; either answer can be
 * replaced.
 *
 * @param  array<string, mixed>  $token
 */
function answerLinkedInSignIn(array $token = [], ?Closure $member = null): void
{
    Http::fake([
        'www.linkedin.com/oauth/v2/accessToken' => Http::response([...jsonFixture('linkedin/token'), ...$token]),
        'api.linkedin.com/rest/adAccountUsers*' => $member ?? Http::response(jsonFixture('linkedin/ad_account_users')),
    ]);
}

/**
 * Start connecting a LinkedIn member as the user and return the state
 * LinkedIn is given.
 */
function startLinkedInSignIn(User $user, Organization $organization, string $name = 'Priya (LinkedIn)'): string
{
    $response = test()->actingAs($user)->get(route('ad-platforms.connect', ['platform' => 'linkedin', 'organization' => $organization->slug, 'name' => $name]));
    $response->assertRedirect();
    parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);

    return (string) $query['state'];
}

it('sends a member who manages integrations to LinkedIn\'s consent screen for reading ad accounts and their figures', function () {
    $response = $this->actingAs($this->admin)->get(route('ad-platforms.connect', ['platform' => 'linkedin', 'organization' => $this->organization->slug, 'name' => ' Priya (LinkedIn) ']));

    $location = (string) $response->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
    expect(strtok($location, '?'))->toBe('https://www.linkedin.com/oauth/v2/authorization')
        ->and($location)->toContain('scope=r_ads%20r_ads_reporting')
        ->and($query)->toMatchArray([
            'response_type' => 'code',
            'client_id' => '86fli0linkedin',
            'redirect_uri' => 'https://fli.example.com/oauth/linkedin/callback',
            'scope' => 'r_ads r_ads_reporting',
        ])
        ->and($query['state'])->toHaveLength(40)
        ->and(session('ad_platform_oauth'))->toMatchArray(['state' => $query['state'], 'platform' => 'linkedin', 'name' => 'Priya (LinkedIn)', 'organization_id' => $this->organization->id, 'user_id' => $this->admin->id]);
});

it('lets only members who manage integrations of that organization start connecting', function (Closure $member) {
    $this->actingAs($member())->get(route('ad-platforms.connect', ['platform' => 'linkedin', 'organization' => $this->organization->slug, 'name' => 'Priya']))->assertForbidden();

    expect(session('ad_platform_oauth'))->toBeNull();
})->with([
    'an account manager' => [fn (): User => User::factory()->role(UserRole::AccountManager)->create()],
    'a member of another organization' => [fn (): User => User::factory()->role(UserRole::IntegrationAdmin, Organization::factory()->create())->create()],
]);

it('sends a visitor who is not signed in to the sign-in page', function () {
    $this->get(route('ad-platforms.connect', ['platform' => 'linkedin', 'organization' => $this->organization->slug, 'name' => 'Priya']))->assertRedirect(route('filament.admin.auth.login'));
});

it('connects only platforms whose users FLI connects this way', function (string $platform) {
    $this->actingAs($this->admin)->get('/oauth/'.$platform.'/connect/'.$this->organization->slug.'?name=Priya')->assertNotFound();
    $this->actingAs($this->admin)->get('/oauth/'.$platform.'/callback?state=x&code=y')->assertNotFound();
})->with(['meta', 'microsoft', 'tiktok']);

it('refuses a platform FLI does not connect this way even if an address reaches it', function (string $platform) {
    $controller = app(AdPlatformOAuthController::class);

    expect(fn () => $controller->callback(HttpRequest::create('/oauth/'.$platform.'/callback'), $platform, app(AdPlatformConnections::class)))->toThrow(NotFoundHttpException::class)
        ->and(fn () => $controller->connect(tap(HttpRequest::create('/oauth/'.$platform.'/connect'), fn (HttpRequest $request) => $request->setUserResolver(fn () => $this->admin)), $platform, $this->organization, app(AdPlatformConnections::class)))->toThrow(NotFoundHttpException::class);
})->with(['meta', 'microsoft', 'google']);

it('says so when FLI\'s LinkedIn app is not configured', function () {
    config(['fynnhub.linkedin_ads.client_secret' => null]);

    $this->actingAs($this->admin)->get(route('ad-platforms.connect', ['platform' => 'linkedin', 'organization' => $this->organization->slug, 'name' => 'Priya']))
        ->assertRedirect('https://fli.example.com/admin/'.$this->organization->slug.'/ad-platform-connections');

    expect(session('ad_platform_oauth'))->toBeNull();
    Notification::assertNotified(Notification::make()->title('LinkedIn sign-in is not set up')->body('FLI\'s LinkedIn app is not configured on this server.')->danger());
});

it('asks for a name before sending the member to LinkedIn', function (array $query) {
    $this->actingAs($this->admin)->get(route('ad-platforms.connect', ['platform' => 'linkedin', 'organization' => $this->organization->slug, ...$query]))
        ->assertRedirect('https://fli.example.com/admin/'.$this->organization->slug.'/ad-platform-connections');

    expect(session('ad_platform_oauth'))->toBeNull();
    Notification::assertNotified(Notification::make()->title('Not connected')->body('Give the connection a name of up to 100 characters.')->danger());
})->with([
    'no name' => [[]],
    'only spaces' => [['name' => '   ']],
    'a name too long' => [['name' => str_repeat('é', 101)]],
    'a name given twice' => [['name' => ['Priya', 'Ravi']]],
]);

it('saves the LinkedIn member LinkedIn signed in, with their token encrypted', function () {
    answerLinkedInSignIn();
    $state = startLinkedInSignIn($this->admin, $this->organization, str_repeat('é', 100));

    $this->get(route('ad-platforms.callback', ['platform' => 'linkedin', 'state' => $state, 'code' => 'AQTcode']))
        ->assertRedirect('https://fli.example.com/admin/'.$this->organization->slug.'/ad-platform-connections');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://www.linkedin.com/oauth/v2/accessToken'
        && $request->isForm()
        && $request['grant_type'] === 'authorization_code'
        && $request['code'] === 'AQTcode'
        && $request['redirect_uri'] === 'https://fli.example.com/oauth/linkedin/callback'
        && $request['client_id'] === '86fli0linkedin'
        && $request['client_secret'] === 'WPL_AP1.test-client-secret');
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.linkedin.com/rest/adAccountUsers?q=authenticatedUser'
        && $request->hasHeader('Authorization', 'Bearer AQUvlL_DYEzvT2wz1QJiEPeLioeA')
        && $request->hasHeader('Linkedin-Version', '202611')
        && $request->hasHeader('X-Restli-Protocol-Version', '2.0.0'));
    expect(AdPlatformConnection::query()->sole())
        ->platform->toBe(AdPlatform::LinkedIn)
        ->external_user->toBe('urn:li:person:K1RwyVNukt')
        ->name->toBe(str_repeat('é', 100))
        ->scopes->toBe(['r_ads', 'r_ads_reporting'])
        ->access_token->toBe('AQUvlL_DYEzvT2wz1QJiEPeLioeA')
        ->access_token_expires_at->toEqual(now()->addSeconds(5184000))
        ->refresh_token->toBeNull()
        ->refresh_token_expires_at->toBeNull()
        ->is_active->toBeTrue()
        ->checked_at->toEqual(now())
        ->connected_by_user_id->toBe($this->admin->id)
        ->and(DB::table('ad_platform_connections')->value('access_token'))->not->toContain('AQUvlL_DYEzvT2wz1QJiEPeLioeA')
        ->and(session('ad_platform_oauth'))->toBeNull()
        ->and(HttpCallLog::query()->orderBy('id')->pluck('operation')->all())->toBe(['linkedin_oauth_token', 'linkedin_member'])
        ->and(HttpCallLog::query()->pluck('url')->implode(' '))->not->toContain('AQTcode');
    Notification::assertNotified(Notification::make()->title('Connected '.str_repeat('é', 100))->success());
});

it('saves the refresh token LinkedIn gives its marketing partners, and how long LinkedIn keeps the access when it does not say', function () {
    answerLinkedInSignIn(['expires_in' => null, 'refresh_token' => 'AQXrefresh', 'refresh_token_expires_in' => 31536000, 'scope' => 'r_ads_reporting r_ads r_organization_social']);
    $state = startLinkedInSignIn($this->admin, $this->organization);

    $this->get(route('ad-platforms.callback', ['platform' => 'linkedin', 'state' => $state, 'code' => 'AQTcode']))->assertRedirect();

    expect(AdPlatformConnection::query()->sole())
        ->scopes->toBe(['r_ads_reporting', 'r_ads', 'r_organization_social'])
        ->access_token_expires_at->toEqual(now()->addSeconds(5184000))
        ->refresh_token->toBe('AQXrefresh')
        ->refresh_token_expires_at->toEqual(now()->addSeconds(31536000));
});

it('saves no refresh token when LinkedIn sends an empty one', function () {
    answerLinkedInSignIn(['refresh_token' => '', 'refresh_token_expires_in' => 31536000]);
    $state = startLinkedInSignIn($this->admin, $this->organization);

    $this->get(route('ad-platforms.callback', ['platform' => 'linkedin', 'state' => $state, 'code' => 'AQTcode']))->assertRedirect();

    expect(AdPlatformConnection::query()->sole())->refresh_token->toBeNull()->refresh_token_expires_at->toBeNull();
});

it('refuses a callback whose sign-in did not start here, and saves nothing', function (Closure $tamper) {
    Http::fake();
    $state = startLinkedInSignIn($this->admin, $this->organization);
    [$user, $query] = $tamper($state, $this->admin);

    $this->actingAs($user)->get(route('ad-platforms.callback', ['platform' => 'linkedin', ...$query]))->assertForbidden();

    Http::assertNothingSent();
    expect(AdPlatformConnection::query()->count())->toBe(0);
})->with([
    'another state' => [fn (string $state, User $admin): array => [$admin, ['state' => str_repeat('x', 40), 'code' => 'code']]],
    'no state' => [fn (string $state, User $admin): array => [$admin, ['code' => 'code']]],
    'a state given twice' => [fn (string $state, User $admin): array => [$admin, ['state' => [$state, $state], 'code' => 'code']]],
    'another member\'s session' => [fn (string $state, User $admin): array => [User::factory()->role(UserRole::IntegrationAdmin)->create(), ['state' => $state, 'code' => 'code']]],
]);

it('refuses a callback for another platform than the sign-in started for', function () {
    Http::fake();

    $this->actingAs($this->admin)
        ->withSession(['ad_platform_oauth' => ['state' => str_repeat('s', 40), 'platform' => 'microsoft', 'name' => 'Priya', 'organization_id' => $this->organization->id, 'user_id' => $this->admin->id, 'started_at' => now()->getTimestamp()]])
        ->get(route('ad-platforms.callback', ['platform' => 'linkedin', 'state' => str_repeat('s', 40), 'code' => 'code']))
        ->assertForbidden();

    Http::assertNothingSent();
});

it('refuses a callback when no sign-in was started', function () {
    Http::fake();

    $this->actingAs($this->admin)->get(route('ad-platforms.callback', ['platform' => 'linkedin', 'state' => str_repeat('x', 40), 'code' => 'code']))->assertForbidden();

    Http::assertNothingSent();
});

it('refuses a state used once already', function () {
    answerLinkedInSignIn();
    $state = startLinkedInSignIn($this->admin, $this->organization);
    $this->get(route('ad-platforms.callback', ['platform' => 'linkedin', 'state' => $state, 'code' => 'first']))->assertRedirect();

    $this->get(route('ad-platforms.callback', ['platform' => 'linkedin', 'state' => $state, 'code' => 'second']))->assertForbidden();

    Http::assertSentCount(2);
});

it('refuses a member who lost the permission while on LinkedIn\'s screen', function () {
    Http::fake();
    $state = startLinkedInSignIn($this->admin, $this->organization);
    $this->admin->membershipIn($this->organization)->update(['role' => UserRole::AccountManager]);

    $this->get(route('ad-platforms.callback', ['platform' => 'linkedin', 'state' => $state, 'code' => 'code']))->assertForbidden();

    Http::assertNothingSent();
});

it('saves nothing when the member refused, took too long, or LinkedIn withheld access, and says why', function (array $token, ?Closure $member, ?int $minutesLater, array $query, string $told) {
    answerLinkedInSignIn($token, $member);
    $state = startLinkedInSignIn($this->admin, $this->organization);
    $this->travel($minutesLater ?? 1)->minutes();

    $this->get(route('ad-platforms.callback', ['platform' => 'linkedin', 'state' => $state, ...$query]))
        ->assertRedirect('https://fli.example.com/admin/'.$this->organization->slug.'/ad-platform-connections');

    expect(AdPlatformConnection::query()->count())->toBe(0);
    Notification::assertNotified(Notification::make()->title('LinkedIn not connected')->body($told)->danger());
})->with([
    'the member cancelled signing in' => [[], null, null, ['error' => 'user_cancelled_login', 'error_description' => 'The user cancelled LinkedIn login'], 'The consent screen was closed or access was refused.'],
    'the member refused access' => [[], null, null, ['error' => 'user_cancelled_authorize', 'code' => 'code'], 'The consent screen was closed or access was refused.'],
    'another error' => [[], null, null, ['error' => 'unauthorized_scope_error'], 'LinkedIn answered: unauthorized_scope_error'],
    'no code' => [[], null, null, [], 'LinkedIn sent no sign-in code. Connect again.'],
    'a code given twice' => [[], null, null, ['code' => ['a', 'b']], 'LinkedIn sent no sign-in code. Connect again.'],
    'after 16 minutes' => [[], null, 16, ['code' => 'code'], 'The sign-in took more than 15 minutes. Start again.'],
    'a code LinkedIn refuses' => [['access_token' => null, 'error' => 'invalid_request', 'error_description' => 'Unable to retrieve access token: appid/redirect uri/code verifier does not match authorization code'], null, null, ['code' => 'code'], 'LinkedIn did not connect the member: invalid_request: Unable to retrieve access token: appid/redirect uri/code verifier does not match authorization code'],
    'without reporting access' => [['scope' => 'r_ads'], null, null, ['code' => 'code'], 'LinkedIn did not give FLI r_ads_reporting. FLI\'s LinkedIn app needs the Advertising API product; connect again and allow access.'],
    'without any access' => [['scope' => ''], null, null, ['code' => 'code'], 'LinkedIn did not give FLI r_ads and r_ads_reporting. FLI\'s LinkedIn app needs the Advertising API product; connect again and allow access.'],
    'a member without a role on any ad account' => [[], fn () => Http::response(['elements' => [], 'paging' => ['count' => 10, 'start' => 0]]), null, ['code' => 'code'], 'The LinkedIn member has no role on any ad account. Give them a role (Viewer is enough) in Campaign Manager, then connect again.'],
    'a member ID LinkedIn does not use' => [[], fn () => Http::response(['elements' => [['user' => 'urn:li:organization:123', 'role' => 'VIEWER']]]), null, ['code' => 'code'], 'LinkedIn did not say which member signed in. Connect again.'],
    'a member ID with a path in it' => [[], fn () => Http::response(['elements' => [['user' => 'urn:li:person:../K1R', 'role' => 'VIEWER']]]), null, ['code' => 'code'], 'LinkedIn did not say which member signed in. Connect again.'],
    'the member lookup refused' => [[], fn () => Http::response(['status' => 403, 'serviceErrorCode' => 100, 'code' => 'ACCESS_DENIED', 'message' => 'Not enough permissions to access: adAccountUsers.FINDER-authenticatedUser.20261101'], 403), null, ['code' => 'code'], 'LinkedIn did not say which member signed in: Not enough permissions to access: adAccountUsers.FINDER-authenticatedUser.20261101'],
    'LinkedIn down' => [[], fn () => Http::response(null, 503), null, ['code' => 'code'], 'LinkedIn did not say which member signed in: LinkedIn answered 503.'],
]);

it('saves the member to the organization the sign-in started from, separately for each organization', function () {
    $other = Organization::factory()->create();
    $member = User::factory()->role(UserRole::IntegrationAdmin)->role(UserRole::IntegrationAdmin, $other)->create();
    $here = AdPlatformConnection::factory()->create(['external_user' => 'urn:li:person:K1RwyVNukt', 'name' => 'Priya here']);
    answerLinkedInSignIn();
    $state = startLinkedInSignIn($member, $other, 'Priya there');

    $this->get(route('ad-platforms.callback', ['platform' => 'linkedin', 'state' => $state, 'code' => 'code']))
        ->assertRedirect('https://fli.example.com/admin/'.$other->slug.'/ad-platform-connections');

    expect(AdPlatformConnection::query()->withoutGlobalScopes()->where('organization_id', $other->id)->sole())->name->toBe('Priya there')->external_user->toBe('urn:li:person:K1RwyVNukt')
        ->and($here->fresh())->name->toBe('Priya here')->access_token->toBe($here->access_token);
});

it('lets nobody connect a LinkedIn member to a suspended organization', function () {
    Http::fake();
    $state = startLinkedInSignIn($this->admin, $this->organization);
    $this->organization->update(['status' => OrganizationStatus::Suspended, 'suspended_at' => now()]);

    $this->get(route('ad-platforms.callback', ['platform' => 'linkedin', 'state' => $state, 'code' => 'code']))->assertForbidden();
    $this->get(route('ad-platforms.connect', ['platform' => 'linkedin', 'organization' => $this->organization->slug, 'name' => 'Priya']))->assertForbidden();

    Http::assertNothingSent();
    expect(AdPlatformConnection::query()->count())->toBe(0);
});

it('updates the same member when connected again under a new name, and clears their alerts', function () {
    $connection = AdPlatformConnection::factory()->inactive()->create(['external_user' => 'urn:li:person:K1RwyVNukt', 'name' => 'Old name', 'last_error' => 'LinkedIn no longer accepts this sign-in (expired). Connect the member again.']);
    $alerts = app(AlertManager::class);
    TenantContext::run($this->organization, function () use ($alerts, $connection): void {
        $alerts->raise($connection->invalidAlertKey(), AlertSeverity::Critical, 'LinkedIn no longer accepts a connected member', null, Integration::LinkedIn);
        $alerts->raise($connection->expiringAlertKey(), AlertSeverity::Warning, 'LinkedIn access of Old name runs out soon', null, Integration::LinkedIn);
    });
    answerLinkedInSignIn();
    $state = startLinkedInSignIn($this->admin, $this->organization, 'Priya (LinkedIn)');

    $this->get(route('ad-platforms.callback', ['platform' => 'linkedin', 'state' => $state, 'code' => 'code']))->assertRedirect();

    expect(AdPlatformConnection::query()->sole())
        ->id->toBe($connection->id)
        ->name->toBe('Priya (LinkedIn)')
        ->is_active->toBeTrue()
        ->access_token->toBe('AQUvlL_DYEzvT2wz1QJiEPeLioeA')
        ->last_error->toBeNull()
        ->and(Alert::query()->pluck('status')->all())->toBe([AlertStatus::Resolved, AlertStatus::Resolved]);
});

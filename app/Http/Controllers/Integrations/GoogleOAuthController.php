<?php

namespace App\Http\Controllers\Integrations;

use App\Enums\Permission;
use App\Filament\Resources\GoogleConnections\GoogleConnectionResource;
use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\User;
use App\Services\Google\GoogleConnections;
use App\Services\Google\GoogleOAuth;
use App\Services\Google\GoogleOAuthException;
use App\Services\Platform\OrganizationSecurity;
use App\Support\Tenancy\TenantContext;
use Filament\Notifications\Notification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Connecting a Google account: a member who manages integrations is sent
 * to Google's consent screen with a one-time state kept in their session,
 * and Google sends them back here with a code. The callback checks the
 * state, the member and their permission again before saving anything.
 */
class GoogleOAuthController extends Controller
{
    /**
     * Minutes a member has to finish Google's consent screen.
     */
    private const int StateLifetimeMinutes = 15;

    public function __construct(private OrganizationSecurity $security) {}

    public function connect(Request $request, Organization $organization, GoogleOAuth $oauth): RedirectResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return redirect()->route('filament.admin.auth.login');
        }

        abort_unless($this->mayConnect($user, $organization), 403);

        if (($refusal = $this->security->enforce($user, $organization)) !== null) {
            return $refusal;
        }

        if (! $oauth->isConfigured()) {
            Notification::make()->title('Google sign-in is not set up')->body('FLI\'s Google OAuth client is not configured on this server (GOOGLE_OAUTH_CLIENT_ID and GOOGLE_OAUTH_CLIENT_SECRET).')->danger()->send();

            return redirect()->to(GoogleConnectionResource::getUrl('index', tenant: $organization));
        }

        $state = Str::random(40);
        $request->session()->put('google_oauth', [
            'state' => $state,
            'organization_id' => $organization->getKey(),
            'user_id' => $user->getKey(),
            'started_at' => now()->getTimestamp(),
        ]);

        return redirect()->away($oauth->authorizationUrl($state));
    }

    public function callback(Request $request, GoogleConnections $connections): RedirectResponse
    {
        $pending = $request->session()->pull('google_oauth');
        $user = $request->user();

        abort_unless(
            is_array($pending)
                && $user instanceof User
                && ($pending['user_id'] ?? null) === $user->getKey()
                && is_string($request->query('state'))
                && hash_equals((string) ($pending['state'] ?? ''), $request->query('state')),
            403,
        );

        $organization = Organization::query()->find($pending['organization_id'] ?? null);

        abort_unless($organization instanceof Organization && $this->mayConnect($user, $organization), 403);

        if (($refusal = $this->security->enforce($user, $organization)) !== null) {
            return $refusal;
        }

        TenantContext::run($organization, function () use ($request, $connections, $pending, $user): void {
            $error = $request->query('error');

            if ((int) ($pending['started_at'] ?? 0) < now()->subMinutes(self::StateLifetimeMinutes)->getTimestamp()) {
                Notification::make()->title('Google account not connected')->body('The sign-in took more than '.self::StateLifetimeMinutes.' minutes. Start again.')->danger()->send();

                return;
            }

            if (is_string($error) || ! is_string($request->query('code'))) {
                Notification::make()->title('Google account not connected')
                    ->body($error === 'access_denied' ? 'Google\'s consent screen was closed or access was refused.' : 'Google answered: '.Str::limit((string) $error, 100))
                    ->danger()->send();

                return;
            }

            try {
                $connection = $connections->complete($request->query('code'), $user);
                Notification::make()->title('Connected '.$connection->label())->success()->send();
            } catch (GoogleOAuthException $exception) {
                Notification::make()->title('Google account not connected')->body($exception->getMessage())->danger()->send();
            }
        });

        return redirect()->to(GoogleConnectionResource::getUrl('index', tenant: $organization));
    }

    private function mayConnect(User $user, Organization $organization): bool
    {
        return $user->canAccessTenant($organization)
            && TenantContext::run($organization, fn (): bool => $user->hasPermission(Permission::ManageIntegrations));
    }
}

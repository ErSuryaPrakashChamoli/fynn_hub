<?php

namespace App\Http\Controllers\Integrations;

use App\Enums\AdPlatform;
use App\Enums\Permission;
use App\Filament\Resources\AdPlatformConnections\AdPlatformConnectionResource;
use App\Http\Controllers\Controller;
use App\Models\AdPlatformConnection;
use App\Models\Organization;
use App\Models\User;
use App\Services\Ads\AdPlatformConnections;
use App\Services\Ads\AdPlatformException;
use App\Services\Platform\OrganizationSecurity;
use App\Support\Tenancy\TenantContext;
use Filament\Notifications\Notification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Connecting a LinkedIn member or a Microsoft Advertising user: a member
 * who manages integrations names the connection and is sent to the
 * platform's consent screen with a one-time state kept in their session;
 * the platform sends them back here with a code. The callback checks the state, the platform, the member
 * and their permission again before saving anything.
 */
class AdPlatformOAuthController extends Controller
{
    /**
     * Minutes a member has to finish the consent screen.
     */
    private const int StateLifetimeMinutes = 15;

    public function __construct(private OrganizationSecurity $security) {}

    public function connect(Request $request, string $platform, Organization $organization, AdPlatformConnections $connections): RedirectResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return redirect()->route('filament.admin.auth.login');
        }

        abort_unless($this->mayConnect($user, $organization), 403);

        if (($refusal = $this->security->enforce($user, $organization)) !== null) {
            return $refusal;
        }

        $platform = self::platform($platform);
        $oauth = $connections->oauth($platform);
        $name = $request->query('name');
        $name = is_string($name) ? $name : '';

        if (! $oauth->isConfigured()) {
            Notification::make()->title($platform->getLabel().' sign-in is not set up')->body('FLI\'s '.$platform->getLabel().' app is not configured on this server.')->danger()->send();

            return redirect()->to(AdPlatformConnectionResource::getUrl('index', tenant: $organization));
        }

        if ($name === '' || mb_strlen($name) > 100) {
            Notification::make()->title('Not connected')->body('Give the connection a name of up to 100 characters.')->danger()->send();

            return redirect()->to(AdPlatformConnectionResource::getUrl('index', tenant: $organization));
        }

        $state = Str::random(40);
        $request->session()->put('ad_platform_oauth', [
            'state' => $state,
            'platform' => $platform->value,
            'name' => $name,
            'organization_id' => $organization->getKey(),
            'user_id' => $user->getKey(),
            'started_at' => now()->getTimestamp(),
        ]);

        return redirect()->away($oauth->authorizationUrl($state));
    }

    public function callback(Request $request, string $platform, AdPlatformConnections $connections): RedirectResponse
    {
        $platform = self::platform($platform);
        $pending = $request->session()->pull('ad_platform_oauth');
        $user = $request->user();

        abort_unless(
            is_array($pending)
                && $user instanceof User
                && ($pending['user_id'] ?? null) === $user->getKey()
                && ($pending['platform'] ?? null) === $platform->value
                && is_string($request->query('state'))
                && hash_equals((string) ($pending['state'] ?? ''), $request->query('state')),
            403,
        );

        $organization = Organization::query()->find($pending['organization_id'] ?? null);

        abort_unless($organization instanceof Organization && $this->mayConnect($user, $organization), 403);

        if (($refusal = $this->security->enforce($user, $organization)) !== null) {
            return $refusal;
        }

        TenantContext::run($organization, function () use ($request, $connections, $pending, $platform, $user): void {
            $error = $request->query('error');
            $title = $platform->getLabel().' not connected';

            if ((int) ($pending['started_at'] ?? 0) < now()->subMinutes(self::StateLifetimeMinutes)->getTimestamp()) {
                Notification::make()->title($title)->body('The sign-in took more than '.self::StateLifetimeMinutes.' minutes. Start again.')->danger()->send();

                return;
            }

            if (is_string($error) || ! is_string($request->query('code'))) {
                Notification::make()->title($title)
                    ->body(match (true) {
                        in_array($error, ['user_cancelled_login', 'user_cancelled_authorize', 'access_denied'], true) => 'The consent screen was closed or access was refused.',
                        is_string($error) => $platform->getLabel().' answered: '.Str::limit($error, 100),
                        default => $platform->getLabel().' sent no sign-in code. Connect again.',
                    })
                    ->danger()->send();

                return;
            }

            try {
                $connection = $connections->complete($platform, $request->query('code'), (string) ($pending['name'] ?? ''), $user);
                Notification::make()->title('Connected '.$connection->label())->success()->send();
            } catch (AdPlatformException $exception) {
                Notification::make()->title($title)->body($exception->getMessage())->danger()->send();
            }
        });

        return redirect()->to(AdPlatformConnectionResource::getUrl('index', tenant: $organization));
    }

    /**
     * The platform in the address; only those connected this way.
     */
    private static function platform(string $value): AdPlatform
    {
        $platform = AdPlatform::tryFrom($value);

        abort_unless($platform instanceof AdPlatform && in_array($platform, AdPlatformConnection::Platforms, true), 404);

        return $platform;
    }

    private function mayConnect(User $user, Organization $organization): bool
    {
        return $user->canAccessTenant($organization)
            && TenantContext::run($organization, fn (): bool => $user->hasPermission(Permission::ManageIntegrations));
    }
}

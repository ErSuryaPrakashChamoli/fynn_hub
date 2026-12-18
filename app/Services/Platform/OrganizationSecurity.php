<?php

namespace App\Services\Platform;

use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Carbon\CarbonImmutable;
use Filament\Auth\MultiFactor\MultiFactorChallenge;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Auth\Events\Login;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;

/**
 * What an organization asks of everyone who opens it, kept in
 * `settings.security`: two-factor authentication (`require_two_factor`) and
 * signing in again after a number of hours (`session_hours`, counted from
 * the sign-in, whatever the person does meanwhile). The rules apply when
 * the organization is opened, so a person's other organizations keep their
 * own.
 */
class OrganizationSecurity
{
    public const int MaxSessionHours = 720;

    private const string SignedInAt = 'fli.signed_in_at';

    public function __construct(private AuditLogger $audit) {}

    public static function requiresTwoFactor(Organization $organization): bool
    {
        return (bool) ($organization->settings['security']['require_two_factor'] ?? false);
    }

    /**
     * Hours a sign-in lasts; null when the organization sets no limit.
     */
    public static function sessionHours(Organization $organization): ?int
    {
        $hours = $organization->settings['security']['session_hours'] ?? null;

        return is_numeric($hours) && (int) $hours >= 1 ? (int) $hours : null;
    }

    public function hasTwoFactor(User $user): bool
    {
        return MultiFactorChallenge::make()->hasEnabledProviders($user);
    }

    /**
     * Active members who have not set up two-factor authentication.
     */
    public function membersWithoutTwoFactor(Organization $organization): int
    {
        return Membership::query()
            ->where('organization_id', $organization->getKey())
            ->where('is_active', true)
            ->whereHas('user', fn ($query) => $query->where('is_active', true)->whereNull('app_authentication_secret'))
            ->count();
    }

    /**
     * Notes in the session when the person signed in. A browser that was
     * remembered did not sign in now, and when it did is not known, so
     * nothing is noted.
     */
    public function recordSignIn(Login $event): void
    {
        $guard = Auth::guard($event->guard);

        if (! ($guard instanceof StatefulGuard && $guard->viaRemember())) {
            Session::put(self::SignedInAt, now()->getTimestamp());
        }
    }

    /**
     * Where to send a person who does not meet the organization's rules:
     * to sign in again, or to their profile to set up two-factor
     * authentication. Null when they do.
     */
    public function enforce(User $user, Organization $organization): ?RedirectResponse
    {
        $hours = self::sessionHours($organization);

        if ($hours !== null && ! $this->signedInWithin($hours)) {
            return $this->signOut($user, $organization, $hours);
        }

        if (self::requiresTwoFactor($organization) && ! $this->hasTwoFactor($user)) {
            Notification::make('two-factor-required')
                ->title('Set up two-factor authentication')
                ->body($organization->name.' asks its members to use it. Set it up below, then open the organization again.')
                ->warning()
                ->persistent()
                ->send();

            return redirect()->to((string) Filament::getProfileUrl());
        }

        return null;
    }

    private function signedInWithin(int $hours): bool
    {
        $signedInAt = Session::get(self::SignedInAt);

        return is_int($signedInAt) && CarbonImmutable::createFromTimestamp($signedInAt)->addHours($hours)->isFuture();
    }

    /**
     * Ends this browser's session only: the person's other devices keep
     * theirs, each with its own sign-in time.
     */
    private function signOut(User $user, Organization $organization, int $hours): RedirectResponse
    {
        $this->audit->log('auth.session_expired', "Signed out: {$organization->name} asks for a new sign-in every {$hours} hours", $user, ['organization_id' => $organization->getKey(), 'session_hours' => $hours], $user);

        Filament::auth()->logoutCurrentDevice();

        Session::invalidate();
        Session::regenerateToken();

        Notification::make('session-expired')
            ->title('Sign in again')
            ->body($organization->name.' asks its members to sign in again after '.$hours.' '.($hours === 1 ? 'hour' : 'hours').'.')
            ->warning()
            ->persistent()
            ->send();

        return redirect()->guest((string) Filament::getLoginUrl());
    }
}

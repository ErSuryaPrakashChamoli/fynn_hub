<?php

namespace App\Services\Platform;

use App\Enums\AlertSeverity;
use App\Enums\OperatingMode;
use App\Models\Signup;
use App\Models\User;
use App\Notifications\ConfirmSignup;
use App\Services\Audit\AuditLogger;
use App\Services\Monitoring\AlertManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * A new business signs itself up: it asks, confirms its email address, and
 * only then gets an account and an organization on a trial. Open only when
 * the platform switched it on and published its terms and privacy notice.
 */
class SelfSignup
{
    public function __construct(
        private OrganizationProvisioner $provisioner,
        private AuditLogger $audit,
        private AlertManager $alerts,
    ) {}

    public function isOpen(): bool
    {
        return (bool) config('fynnhub.signup.enabled') && filled(config('fynnhub.signup.terms_url')) && filled(config('fynnhub.signup.privacy_url'));
    }

    /**
     * Take a signup and email its answer. The caller is told the same
     * whether or not the address has an account.
     *
     * @param  array{email: string, name: string, organization_name: string, operating_mode: OperatingMode|string, timezone: string}  $details
     */
    public function request(array $details, ?string $ip = null): void
    {
        $this->refuseUnlessOpen();

        if (Signup::query()->where('created_at', '>=', now()->subDay())->count() >= (int) config('fynnhub.signup.max_per_day')) {
            TenantContext::run(null, fn () => $this->alerts->raise('signup.daily_limit', AlertSeverity::Warning, 'Signups are closed for now: the daily limit is reached', 'Raise FLI_SIGNUPS_PER_DAY if these are real businesses.'));

            throw ValidationException::withMessages(['email' => 'We cannot take new signups right now. Please try again tomorrow.']);
        }

        $email = Str::lower(trim($details['email']));

        // Nobody can have an address flooded with our emails.
        if (! RateLimiter::attempt('signup:'.hash('sha256', $email), (int) config('fynnhub.signup.emails_per_day'), fn (): bool => true, 86_400)) {
            return;
        }

        $hours = (int) config('fynnhub.signup.expire_after_hours');
        $link = User::query()->where('email', $email)->exists() ? null : route('filament.admin.signup.complete', ['token' => $this->record($email, $details, $ip, $hours)]);

        Notification::route('mail', $email)->notify(new ConfirmSignup($details['organization_name'], $link, route('filament.admin.auth.login'), $hours));
    }

    public function findPending(string $token): ?Signup
    {
        $signup = $this->isOpen() ? Signup::query()->where('token_hash', Signup::hashToken($token))->first() : null;

        return $signup?->isPending() === true ? $signup : null;
    }

    /**
     * Make the account and its organization, on a trial. The link proved
     * the email address.
     */
    public function complete(Signup $signup, string $password): User
    {
        $this->refuseUnlessOpen();

        return DB::transaction(function () use ($signup, $password): User {
            $locked = Signup::query()->whereKey($signup->getKey())->lockForUpdate()->first();

            if ($locked === null || ! $locked->isPending()) {
                throw ValidationException::withMessages(['signup' => 'This link is no longer valid. Sign up again.']);
            }

            if (User::query()->where('email', $locked->email)->exists()) {
                throw ValidationException::withMessages(['signup' => 'This email address has an account by now. Sign in instead.']);
            }

            $user = User::query()->create(['name' => $locked->name, 'email' => $locked->email, 'password' => $password, 'is_active' => true]);
            $user->forceFill(['email_verified_at' => now()])->save();

            $organization = $this->provisioner->provision(['name' => $locked->organization_name, 'operating_mode' => $locked->operating_mode, 'timezone' => $locked->timezone], owner: $user);

            $locked->forceFill(['completed_at' => now(), 'organization_id' => $organization->getKey()])->save();

            $this->audit->log('organization.signed_up', 'Signed up and accepted the terms', $organization, ['organization_id' => $organization->getKey(), 'terms_url' => $locked->terms_url, 'privacy_url' => $locked->privacy_url, 'terms_accepted_at' => $locked->terms_accepted_at->toIso8601String()], $user);
            TenantContext::run(null, fn () => $this->alerts->raise('signup.completed.'.$organization->getKey(), AlertSeverity::Info, "{$organization->name} signed up", 'On a trial until '.$organization->trial_ends_at?->toDateString().'.'));

            return $user;
        });
    }

    /**
     * Keep the signup, in place of earlier ones for the same address that
     * were not confirmed, and return its token.
     *
     * @param  array{name: string, organization_name: string, operating_mode: OperatingMode|string, timezone: string}  $details
     */
    private function record(string $email, array $details, ?string $ip, int $hours): string
    {
        $token = Str::random(48);

        Signup::query()->where('email', $email)->whereNull('completed_at')->update(['expires_at' => now()]);
        Signup::query()->create([
            'email' => $email,
            'name' => $details['name'],
            'organization_name' => $details['organization_name'],
            'operating_mode' => $details['operating_mode'],
            'timezone' => $details['timezone'],
            'token_hash' => Signup::hashToken($token),
            'terms_accepted_at' => now(),
            'terms_url' => config('fynnhub.signup.terms_url'),
            'privacy_url' => config('fynnhub.signup.privacy_url'),
            'ip_address' => $ip,
            'expires_at' => now()->addHours($hours),
        ]);

        return $token;
    }

    private function refuseUnlessOpen(): void
    {
        if (! $this->isOpen()) {
            throw ValidationException::withMessages(['email' => 'Signup is not open. Contact us to get started.']);
        }
    }
}

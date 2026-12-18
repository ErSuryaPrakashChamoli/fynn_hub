<?php

namespace App\Listeners;

use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Platform\OrganizationSecurity;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;

/**
 * Audits sign-ins, failed sign-ins and sign-outs, stamps the user's last
 * login time and IP, and notes in the session when they signed in (for
 * organizations that limit how long a sign-in lasts).
 *
 * Registered by event discovery: each handle* method listens to the event
 * type of its parameter.
 */
class RecordAuthenticationActivity
{
    public function __construct(private AuditLogger $audit, private OrganizationSecurity $security) {}

    public function handleLogin(Login $event): void
    {
        if (! $event->user instanceof User) {
            return;
        }

        $this->security->recordSignIn($event);
        $event->user->forceFill(['last_login_at' => now(), 'last_login_ip' => request()->ip()])->saveQuietly();

        $this->audit->log('auth.login', 'Signed in', $event->user, user: $event->user);
    }

    public function handleFailed(Failed $event): void
    {
        $email = (string) ($event->credentials['email'] ?? '');

        $this->audit->log('auth.failed', 'Failed sign-in attempt', $event->user instanceof User ? $event->user : null, [
            'email' => $email === '' ? null : $email,
        ]);
    }

    public function handleLogout(Logout $event): void
    {
        if ($event->user instanceof User) {
            $this->audit->log('auth.logout', 'Signed out', $event->user, user: $event->user);
        }
    }
}

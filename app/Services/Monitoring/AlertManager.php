<?php

namespace App\Services\Monitoring;

use App\Enums\AlertSeverity;
use App\Enums\AlertStatus;
use App\Enums\Integration;
use App\Enums\UserRole;
use App\Models\Alert;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use App\Notifications\AlertRaised;
use App\Services\Audit\AuditLogger;
use App\Support\Tenancy\TenantContext;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Throwable;

/**
 * Raises and resolves operational alerts. One open alert exists per key in
 * each organization (and once more for the platform, outside any tenant):
 * repeats increase its count. Notifications go out when an alert opens or
 * escalates, and at most every 30 minutes while it stays open.
 */
class AlertManager
{
    public function __construct(private AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $context
     */
    public function raise(string $key, AlertSeverity $severity, string $title, ?string $message = null, ?Integration $integration = null, array $context = []): Alert
    {
        $alert = Alert::query()
            ->where('organization_id', TenantContext::id())
            ->where('key', $key)
            ->whereIn('status', [AlertStatus::Open, AlertStatus::Acknowledged])
            ->latest('id')
            ->first();

        if ($alert === null) {
            $alert = Alert::query()->create([
                'key' => Str::limit($key, 150, ''),
                'integration' => $integration,
                'severity' => $severity,
                'status' => AlertStatus::Open,
                'title' => Str::limit($title, 250),
                'message' => $message,
                'context' => $context === [] ? null : $context,
                'occurrences' => 1,
                'first_seen_at' => now(),
                'last_seen_at' => now(),
            ]);

            $this->notify($alert);

            return $alert;
        }

        $escalated = $this->rank($severity) > $this->rank($alert->severity);

        $alert->forceFill([
            'severity' => $escalated ? $severity : $alert->severity,
            'title' => Str::limit($title, 250),
            'message' => $message,
            'context' => $context === [] ? $alert->context : $context,
            'occurrences' => $alert->occurrences + 1,
            'last_seen_at' => now(),
        ])->save();

        if ($escalated || $alert->notified_at === null || $alert->notified_at->lt(now()->subMinutes(30))) {
            $this->notify($alert);
        }

        return $alert;
    }

    /**
     * Resolve the open alert with this key, if any.
     */
    public function resolve(string $key, ?string $note = null): void
    {
        Alert::query()
            ->where('organization_id', TenantContext::id())
            ->where('key', $key)
            ->whereIn('status', [AlertStatus::Open, AlertStatus::Acknowledged])
            ->get()
            ->each(fn (Alert $alert) => $alert->forceFill([
                'status' => AlertStatus::Resolved,
                'resolved_at' => now(),
                'context' => $note === null ? $alert->context : [...$alert->context ?? [], 'resolution' => $note],
            ])->save());
    }

    /**
     * An organization's alerts go to its alert address (or its owners);
     * platform alerts go to the platform operator's address and webhook.
     */
    private function notify(Alert $alert): void
    {
        [$email, $webhook] = $alert->organization_id === null
            ? [config('fynnhub.monitoring.alert_email'), config('fynnhub.monitoring.alert_webhook_url')]
            : [$this->organizationRecipients($alert->organization_id), null];

        if (blank($email) && blank($webhook)) {
            return;
        }

        $routes = Notification::route('mail', $email);

        if (filled($webhook)) {
            $routes->route('fynnhub-webhook', $webhook);
        }

        if ($this->send($routes, new AlertRaised($alert))) {
            $alert->forceFill(['notified_at' => now()])->save();
        }
    }

    /**
     * Through the queue, except for what the queue cannot carry: alerts
     * about itself, and every alert while it takes nothing. Those are sent
     * here and now, one channel at a time, so that a mail server that is
     * down too does not hold back the webhook.
     */
    private function send(AnonymousNotifiable $routes, AlertRaised $notification): bool
    {
        if ($notification->alert->integration !== Integration::Queue) {
            try {
                $routes->notify($notification);

                return true;
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        $sent = false;

        foreach ($notification->via($routes) as $channel) {
            $sent = rescue(function () use ($routes, $notification, $channel): bool {
                Notification::sendNow($routes, $notification, [$channel]);

                return true;
            }, false) || $sent;
        }

        return $sent;
    }

    /**
     * @return list<string>|string|null
     */
    private function organizationRecipients(int $organizationId): array|string|null
    {
        $organization = Organization::query()->find($organizationId);
        $configured = data_get($organization?->settings, 'alert_email');

        if (filled($configured)) {
            return (string) $configured;
        }

        $owners = Membership::query()
            ->where('organization_id', $organizationId)
            ->where('role', UserRole::Owner)
            ->where('is_active', true)
            ->with('user')
            ->get()
            ->map(fn (Membership $membership): ?string => $membership->user?->email)
            ->filter()
            ->values()
            ->all();

        return $owners === [] ? null : $owners;
    }

    private function rank(AlertSeverity $severity): int
    {
        return array_search($severity, AlertSeverity::cases(), true);
    }

    public function acknowledge(Alert $alert, User $user): void
    {
        $alert->forceFill([
            'status' => AlertStatus::Acknowledged,
            'acknowledged_by' => $user->getKey(),
            'acknowledged_at' => now(),
        ])->save();

        $this->audit->log('alert.acknowledged', "Alert \"{$alert->title}\" acknowledged", $alert, user: $user);
    }

    /**
     * Close an alert by hand. If the problem continues, the next check opens
     * a new alert for the same key.
     */
    public function resolveManually(Alert $alert, User $user, ?string $note = null): void
    {
        $alert->forceFill([
            'status' => AlertStatus::Resolved,
            'resolved_at' => now(),
            'context' => $note === null ? $alert->context : [...$alert->context ?? [], 'resolution' => $note],
        ])->save();

        $this->audit->log('alert.resolved', "Alert \"{$alert->title}\" resolved", $alert, ['note' => $note], $user);
    }
}

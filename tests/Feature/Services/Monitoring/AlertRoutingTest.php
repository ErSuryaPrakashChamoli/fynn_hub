<?php

use App\Enums\AlertSeverity;
use App\Enums\UserRole;
use App\Models\User;
use App\Notifications\AlertRaised;
use App\Services\Monitoring\AlertManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    config(['fynnhub.monitoring.alert_email' => 'platform-ops@example.com', 'fynnhub.monitoring.alert_webhook_url' => null]);
    User::factory()->role(UserRole::Owner)->create(['email' => 'owner@example.com']);
    User::factory()->role(UserRole::Analyst)->create(['email' => 'analyst@example.com']);
});

function alertMailRecipients(): array
{
    $recipients = [];

    Notification::assertSentOnDemand(AlertRaised::class, function (AlertRaised $notification, array $channels, AnonymousNotifiable $notifiable) use (&$recipients): bool {
        $recipients[] = $notifiable->routes['mail'];

        return true;
    });

    return $recipients;
}

it('sends an organization\'s alerts to its owners when no alert email is set', function () {
    app(AlertManager::class)->raise('lms.down', AlertSeverity::Critical, 'The LMS API is not responding');

    expect(alertMailRecipients())->toBe([['owner@example.com']]);
});

it('sends an organization\'s alerts to its own alert email when set', function () {
    $this->organization->update(['settings' => ['alert_email' => 'alerts@tenant.example.com']]);

    app(AlertManager::class)->raise('lms.down', AlertSeverity::Critical, 'The LMS API is not responding');

    expect(alertMailRecipients())->toBe(['alerts@tenant.example.com']);
});

it('sends platform alerts to the platform address only', function () {
    TenantContext::run(null, fn () => app(AlertManager::class)->raise('queue.down', AlertSeverity::Critical, 'Queue backend unreachable'));

    expect(alertMailRecipients())->toBe(['platform-ops@example.com']);
});

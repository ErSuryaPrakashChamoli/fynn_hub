<?php

use App\Enums\AlertSeverity;
use App\Enums\HealthStatus;
use App\Enums\Integration;
use App\Models\Alert;
use App\Models\IntegrationHealthCheck;
use App\Notifications\AlertRaised;
use App\Services\Lms\TenantLmsClient;
use App\Services\Monitoring\AlertManager;
use App\Services\Monitoring\IntegrationMonitor;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    TenantContext::set(null);
    Http::preventStrayRequests();
    Http::fake(['chat.example.com/*' => Http::response()]);
    config(['fynnhub.monitoring.alert_email' => 'platform-ops@example.com', 'fynnhub.monitoring.alert_webhook_url' => 'https://chat.example.com/hook']);
});

/**
 * How many emails about this alert really went out, and how many calls of
 * the webhook. Errors on the way raise alerts of their own.
 */
function alertsSentOut(string $title = 'Something is down'): array
{
    return [
        'emails' => Mail::mailer('array')->getSymfonyTransport()->messages()->filter(fn ($sent): bool => str_contains($sent->getOriginalMessage()->getSubject(), $title))->count(),
        'webhooks' => Http::recorded(fn ($request): bool => str_contains((string) $request['text'], $title))->count(),
    ];
}

function raiseAlert(Integration $integration = Integration::Lms): Alert
{
    return app(AlertManager::class)->raise('something.down', AlertSeverity::Critical, 'Something is down', integration: $integration);
}

it('sends alerts about the queue without the queue', function () {
    Queue::fake();

    expect(raiseAlert(Integration::Queue)->notified_at)->not->toBeNull()
        ->and(alertsSentOut())->toBe(['emails' => 1, 'webhooks' => 1]);
    Queue::assertNothingPushed();
});

it('leaves other alerts to the queue', function () {
    Queue::fake();

    expect(raiseAlert()->notified_at)->not->toBeNull()
        ->and(alertsSentOut())->toBe(['emails' => 0, 'webhooks' => 0]);
    Queue::assertPushed(SendQueuedNotifications::class, fn (SendQueuedNotifications $job): bool => $job->notification instanceof AlertRaised);
});

it('sends every alert itself while the queue takes nothing', function () {
    Exceptions::fake();
    config(['queue.default' => 'unreachable']);

    expect(raiseAlert()->notified_at)->not->toBeNull()
        ->and(alertsSentOut())->toBe(['emails' => 1, 'webhooks' => 1]);
    Exceptions::assertReported(fn (InvalidArgumentException $error): bool => str_contains($error->getMessage(), '[unreachable] queue connection'));
});

it('still calls the webhook when the mail server is down too', function () {
    config(['mail.default' => 'unreachable']);

    expect(raiseAlert(Integration::Queue)->notified_at)->not->toBeNull()
        ->and(alertsSentOut())->toBe(['emails' => 0, 'webhooks' => 1]);
});

it('counts an alert as sent when only the webhook failed', function () {
    config(['fynnhub.monitoring.alert_webhook_url' => 'https://broken.example.com/hook']);
    Http::fake(['broken.example.com/*' => Http::response(status: 500)]);

    expect(raiseAlert(Integration::Queue)->notified_at)->not->toBeNull()
        ->and(alertsSentOut())->toBe(['emails' => 1, 'webhooks' => 1]);
});

it('tries again at the next check when nothing could be sent', function () {
    config(['mail.default' => 'unreachable', 'fynnhub.monitoring.alert_webhook_url' => null]);
    expect(raiseAlert(Integration::Queue)->notified_at)->toBeNull();

    config(['mail.default' => 'array']);
    $alert = raiseAlert(Integration::Queue);

    expect($alert)->occurrences->toBe(2)
        ->and($alert->notified_at)->not->toBeNull()
        ->and(alertsSentOut())->toBe(['emails' => 1, 'webhooks' => 0]);
});

it('checks the queue even when an organization\'s check fails', function () {
    config(['queue.default' => 'redis']);
    $this->mock(MasterSupervisorRepository::class)->shouldReceive('all')->andReturn([]);
    $this->mock(TenantLmsClient::class)->shouldReceive('through')->andThrow(new RuntimeException('The cache is down'));

    expect(fn () => app(IntegrationMonitor::class)->run())->toThrow(RuntimeException::class)
        ->and(IntegrationHealthCheck::latestFor(Integration::Queue))->status->toBe(HealthStatus::Down)
        ->and(alertsSentOut('Background job processing is down'))->toBe(['emails' => 1, 'webhooks' => 1]);
});

<?php

use App\Enums\AlertStatus;
use App\Enums\HealthStatus;
use App\Enums\InboundStatus;
use App\Enums\Integration;
use App\Models\Alert;
use App\Models\HttpCallLog;
use App\Models\InboundMessage;
use App\Models\IntegrationHealthCheck;
use App\Models\Organization;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-12-16 10:00:00');
    config([
        'fynnhub.retention.inbound_message_body_days' => 90,
        'fynnhub.monitoring.http_log_retention_days' => 30,
        'fynnhub.retention.resolved_alert_days' => 180,
    ]);
});

it('drops the bodies of finished requests past retention and keeps what may still be processed', function () {
    $message = fn (InboundStatus $status, string $receivedAt) => InboundMessage::factory()->create([
        'status' => $status,
        'received_at' => $receivedAt,
        'headers' => ['content-type' => 'application/json'],
        'body' => '{"mobile":"9876543210"}',
        'response_body' => ['lead_id' => 1],
    ]);
    $processed = $message(InboundStatus::Processed, '2026-09-17 09:59:59');
    $rejected = $message(InboundStatus::Rejected, '2026-09-01 00:00:00');
    $recent = $message(InboundStatus::Processed, '2026-09-17 10:00:01');
    $held = $message(InboundStatus::Held, '2026-06-01 00:00:00');
    $failed = $message(InboundStatus::Failed, '2026-06-01 00:00:00');
    $foreign = TenantContext::run(Organization::factory()->create(), fn () => $message(InboundStatus::Processed, '2026-06-01 00:00:00'));

    $this->artisan('fynnhub:prune')->assertSuccessful();

    foreach ([$processed, $rejected, $foreign] as $pruned) {
        $pruned = InboundMessage::query()->withoutGlobalScopes()->find($pruned->id);
        expect($pruned)->body->toBeNull()->headers->toBeNull()->response_body->toBe(['lead_id' => 1])
            ->and($pruned->body_pruned_at->toDateTimeString())->toBe('2026-12-16 10:00:00');
    }

    foreach ([$recent, $held, $failed] as $kept) {
        expect($kept->fresh())->body->toBe('{"mobile":"9876543210"}')->body_pruned_at->toBeNull();
    }
});

it('deletes call logs, health checks and resolved alerts past retention in every organization', function () {
    $other = Organization::factory()->create();
    $log = function (string $at): HttpCallLog {
        $log = HttpCallLog::query()->create(['integration' => Integration::Lms, 'operation' => 'lead.create', 'method' => 'POST', 'url' => 'https://lms.example.test/leads', 'status_code' => 200, 'duration_ms' => 120, 'successful' => true]);
        $log->forceFill(['created_at' => $at])->save();

        return $log;
    };
    $check = fn (string $at) => IntegrationHealthCheck::query()->create(['integration' => Integration::Lms, 'status' => HealthStatus::Up, 'checked_at' => $at]);
    $alert = fn (AlertStatus $status, ?string $resolvedAt) => Alert::factory()->create(['status' => $status, 'first_seen_at' => '2026-01-01 00:00:00', 'resolved_at' => $resolvedAt]);

    $log('2026-11-16 09:59:59');
    $keptLog = $log('2026-11-16 10:00:01');
    TenantContext::run($other, fn () => $log('2026-10-01 00:00:00'));

    $check('2026-11-16 09:59:59');
    $keptCheck = $check('2026-11-16 10:00:01');
    TenantContext::run($other, fn () => $check('2026-10-01 00:00:00'));

    $alert(AlertStatus::Resolved, '2026-06-19 09:59:59');
    $recentlyResolved = $alert(AlertStatus::Resolved, '2026-06-19 10:00:01');
    $open = $alert(AlertStatus::Open, null);
    $acknowledged = $alert(AlertStatus::Acknowledged, null);
    TenantContext::run($other, fn () => $alert(AlertStatus::Resolved, '2026-01-02 00:00:00'));

    $this->artisan('fynnhub:prune')
        ->expectsOutputToContain('Pruned 0 request body(ies), 2 HTTP log(s), 2 health check(s), 2 resolved alert(s), 0 unconfirmed signup(s), 0 website event(s).')
        ->assertSuccessful();

    expect(HttpCallLog::query()->withoutGlobalScopes()->pluck('id')->all())->toBe([$keptLog->id])
        ->and(IntegrationHealthCheck::query()->withoutGlobalScopes()->pluck('id')->all())->toBe([$keptCheck->id])
        ->and(Alert::query()->withoutGlobalScopes()->orderBy('id')->pluck('id')->all())->toBe([$recentlyResolved->id, $open->id, $acknowledged->id]);
});

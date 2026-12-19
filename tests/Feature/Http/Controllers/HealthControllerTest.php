<?php

use App\Enums\HealthStatus;
use App\Enums\Integration;
use App\Models\IntegrationHealthCheck;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Schema;

uses(LazilyRefreshDatabase::class);

beforeEach(fn () => $this->freezeSecond());

function queueChecked(int $secondsAgo = 0, HealthStatus $status = HealthStatus::Up): void
{
    TenantContext::run(null, fn () => IntegrationHealthCheck::query()->create(['integration' => Integration::Queue, 'status' => $status, 'checked_at' => now()->subSeconds($secondsAgo)]));
}

it('answers that everything works, without a session', function (HealthStatus $status) {
    queueChecked(15 * 60, $status);

    $response = $this->getJson('/health')->assertOk()->assertExactJson(['status' => 'ok', 'failing' => []]);

    expect($response->headers->getCookies())->toBe([])
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');
})->with(['up' => HealthStatus::Up, 'with failed jobs' => HealthStatus::Degraded]);

it('says when the scheduler has stopped', function (?int $secondsAgo) {
    if ($secondsAgo !== null) {
        queueChecked($secondsAgo, HealthStatus::Down);
    }

    $this->getJson('/health')->assertServiceUnavailable()->assertExactJson(['status' => 'failing', 'failing' => ['scheduler']]);
})->with(['it never ran' => null, 'three runs missed' => 15 * 60 + 1]);

it('says when background jobs are not processed', function () {
    queueChecked(600);
    queueChecked(0, HealthStatus::Down);

    $this->getJson('/health')->assertServiceUnavailable()->assertExactJson(['status' => 'failing', 'failing' => ['background jobs']]);
});

it('says when the cache is down', function () {
    queueChecked();
    config(['cache.default' => 'unreachable']);

    $this->getJson('/health')->assertServiceUnavailable()->assertExactJson(['status' => 'failing', 'failing' => ['cache']]);
});

it('says when the database is down', function () {
    Schema::drop('integration_health_checks');

    $this->getJson('/health')->assertServiceUnavailable()->assertExactJson(['status' => 'failing', 'failing' => ['database']]);
});

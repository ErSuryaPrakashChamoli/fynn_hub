<?php

use App\Enums\AlertSeverity;
use App\Enums\AlertStatus;
use App\Enums\Plan;
use App\Enums\ReputationStatus;
use App\Enums\Sentiment;
use App\Models\Alert;
use App\Models\Organization;
use App\Models\ReputationItem;
use App\Notifications\AlertRaised;
use App\Services\Reputation\ReputationMonitor;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-16 10:00', 'Asia/Kolkata'));
    $this->organization->update(['timezone' => 'Asia/Kolkata', 'settings' => [...(array) $this->organization->settings, 'alert_email' => 'alerts@example.test']]);
    Notification::fake();
});

it('alerts when a response becomes overdue, not again each hour, and clears once all are answered', function () {
    ReputationItem::factory()->create(['author_name' => 'Ravi K', 'rating' => 3, 'sentiment' => Sentiment::Neutral, 'response_due_at' => now()->subHours(2)]);
    ReputationItem::factory()->create(['author_name' => 'Meena S', 'rating' => 3, 'sentiment' => Sentiment::Neutral, 'response_due_at' => now()->addHours(5)]);
    ReputationItem::factory()->create(['status' => ReputationStatus::Responded, 'response_due_at' => now()->subDay()]);
    $monitor = app(ReputationMonitor::class);

    expect($monitor->run())->toBe(1);

    $alert = Alert::query()->where('key', ReputationMonitor::AlertKey)->sole();
    expect($alert)
        ->severity->toBe(AlertSeverity::Warning)
        ->message->toContain('Ravi K on ')
        ->message->toContain('3 stars, due 16 Dec 08:00')
        ->message->not->toContain('Meena S');

    $this->travel(1)->hours();
    $monitor->run();

    Notification::assertSentOnDemandTimes(AlertRaised::class, 1);

    $this->travel(5)->hours();

    expect($monitor->run())->toBe(2)
        ->and($alert->fresh()->message)->toContain('Meena S');
    Notification::assertSentOnDemandTimes(AlertRaised::class, 2);

    ReputationItem::query()->update(['status' => ReputationStatus::Responded]);
    $monitor->run();

    expect($alert->fresh()->status)->toBe(AlertStatus::Resolved);
});

it('makes the alert critical while a negative review waits past its due time', function () {
    ReputationItem::factory()->create(['sentiment' => Sentiment::Neutral, 'response_due_at' => now()->subHour()]);
    ReputationItem::factory()->create(['sentiment' => Sentiment::Negative, 'rating' => 1, 'response_due_at' => now()->subMinutes(10)]);

    app(ReputationMonitor::class)->run();

    expect(Alert::query()->where('key', ReputationMonitor::AlertKey)->sole())
        ->severity->toBe(AlertSeverity::Critical)
        ->title->toBe('Review responses overdue: 2, including negative ones');
});

it('checks only organizations whose plan includes reputation', function () {
    $trial = Organization::factory()->plan(Plan::Trial)->create();
    TenantContext::run($trial, fn (): ReputationItem => ReputationItem::factory()->create(['response_due_at' => now()->subHour()]));
    ReputationItem::factory()->create(['response_due_at' => now()->subHour()]);

    $this->artisan('fynnhub:reputation-overdue')->assertSuccessful();

    expect(Alert::query()->withoutGlobalScopes()->where('key', ReputationMonitor::AlertKey)->pluck('organization_id')->all())->toBe([$this->organization->id]);
});

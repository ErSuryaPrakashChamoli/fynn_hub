<?php

use App\Enums\AlertStatus;
use App\Enums\UserRole;
use App\Filament\Resources\Alerts\Pages\ListAlerts;
use App\Models\Alert;
use App\Models\AuditLog;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

it('acknowledges an open alert', function () {
    $user = User::factory()->role(UserRole::Operations)->create();
    $this->actingAs($user);
    $alert = Alert::factory()->create(['status' => AlertStatus::Open]);

    Livewire::test(ListAlerts::class)
        ->callAction(TestAction::make('acknowledge')->table($alert));

    expect($alert->refresh()->status)->toBe(AlertStatus::Acknowledged)
        ->and($alert->acknowledged_by)->toBe($user->id)
        ->and(AuditLog::query()->where('action', 'alert.acknowledged')->exists())->toBeTrue();
});

it('resolves an alert with a note', function () {
    $this->actingAs(User::factory()->role(UserRole::IntegrationAdmin)->create());
    $alert = Alert::factory()->create(['status' => AlertStatus::Acknowledged, 'context' => ['failed' => 3]]);

    Livewire::test(ListAlerts::class)
        ->callAction(TestAction::make('resolve')->table($alert), data: ['note' => 'LMS deployment finished']);

    expect($alert->refresh()->status)->toBe(AlertStatus::Resolved)
        ->and($alert->resolved_at)->not->toBeNull()
        ->and($alert->context)->toBe(['failed' => 3, 'resolution' => 'LMS deployment finished']);
});

it('does not let an auditor change alerts', function () {
    $this->actingAs(User::factory()->role(UserRole::Auditor)->create());
    $alert = Alert::factory()->create(['status' => AlertStatus::Open]);

    Livewire::test(ListAlerts::class)
        ->assertActionHidden(TestAction::make('acknowledge')->table($alert))
        ->assertActionHidden(TestAction::make('resolve')->table($alert));
});

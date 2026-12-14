<?php

use App\Enums\DeliveryStatus;
use App\Enums\UserRole;
use App\Filament\Resources\OutboundDeliveries\Pages\ListOutboundDeliveries;
use App\Models\AuditLog;
use App\Models\OutboundDelivery;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

it('puts a failed delivery back in the queue and audits who did it', function () {
    $user = User::factory()->role(UserRole::Operations)->create();
    $this->actingAs($user);
    $delivery = OutboundDelivery::factory()->create(['status' => DeliveryStatus::Failed, 'completed_at' => now()->subHour()]);

    Livewire::test(ListOutboundDeliveries::class)
        ->callAction(TestAction::make('retry')->table($delivery))
        ->assertHasNoActionErrors();

    $delivery->refresh();

    expect($delivery->status)->toBe(DeliveryStatus::Retrying)
        ->and($delivery->next_attempt_at)->not->toBeNull()
        ->and($delivery->completed_at)->toBeNull()
        ->and(AuditLog::query()->where('action', 'delivery.retried')->value('user_id'))->toBe($user->id);
});

it('cannot retry a delivery that was already delivered', function () {
    $this->actingAs(User::factory()->role(UserRole::Operations)->create());
    $delivery = OutboundDelivery::factory()->create(['status' => DeliveryStatus::Delivered]);

    Livewire::test(ListOutboundDeliveries::class)
        ->assertActionHidden(TestAction::make('retry')->table($delivery));
});

it('hides retry and cancel from roles that may only view deliveries', function (UserRole $role) {
    $this->actingAs(User::factory()->role($role)->create());
    $delivery = OutboundDelivery::factory()->create(['status' => DeliveryStatus::Retrying]);

    Livewire::test(ListOutboundDeliveries::class)
        ->assertActionHidden(TestAction::make('retry')->table($delivery))
        ->assertActionHidden(TestAction::make('cancel')->table($delivery));
})->with([UserRole::Analyst, UserRole::Auditor]);

it('retries the selected deliveries and skips delivered ones', function () {
    $this->actingAs(User::factory()->role(UserRole::IntegrationAdmin)->create());
    $failed = OutboundDelivery::factory()->create(['status' => DeliveryStatus::Failed]);
    $rejected = OutboundDelivery::factory()->create(['status' => DeliveryStatus::Rejected]);
    $delivered = OutboundDelivery::factory()->create(['status' => DeliveryStatus::Delivered]);

    Livewire::test(ListOutboundDeliveries::class)
        ->selectTableRecords([$failed, $rejected, $delivered])
        ->callAction(TestAction::make('retrySelected')->table()->bulk())
        ->assertNotified('2 deliveries queued for retry');

    expect($failed->refresh()->status)->toBe(DeliveryStatus::Retrying)
        ->and($rejected->refresh()->status)->toBe(DeliveryStatus::Retrying)
        ->and($delivered->refresh()->status)->toBe(DeliveryStatus::Delivered);
});

it('cancels a waiting delivery', function () {
    $this->actingAs(User::factory()->role(UserRole::Operations)->create());
    $delivery = OutboundDelivery::factory()->create(['status' => DeliveryStatus::Retrying, 'next_attempt_at' => now()->addHour()]);

    Livewire::test(ListOutboundDeliveries::class)
        ->callAction(TestAction::make('cancel')->table($delivery));

    expect($delivery->refresh()->status)->toBe(DeliveryStatus::Cancelled)
        ->and($delivery->next_attempt_at)->toBeNull()
        ->and(AuditLog::query()->where('action', 'delivery.cancelled')->exists())->toBeTrue();
});

<?php

use App\Enums\ConversionResult;
use App\Enums\DeliveryStatus;
use App\Enums\DeliveryTarget;
use App\Enums\UserRole;
use App\Filament\Resources\OutboundDeliveries\Pages\ListOutboundDeliveries;
use App\Filament\Resources\OutboundDeliveries\Pages\ViewOutboundDelivery;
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

it('lists and shows a conversion reported to an ad platform with why it was not sent', function () {
    $this->actingAs(User::factory()->role(UserRole::Operations)->create());
    $delivery = OutboundDelivery::factory()->create([
        'target' => DeliveryTarget::MetaConversions,
        'event' => 'conversion.qualified',
        'idempotency_key' => 'conversion:7:41:qualified',
        'payload' => ['destination_id' => 7, 'stage' => 'qualified', 'occurred_at' => now()->toIso8601String()],
        'status' => DeliveryStatus::Cancelled,
        'last_error' => 'Not sent: the person no longer agrees to sharing with ad platforms.',
    ]);

    Livewire::test(ListOutboundDeliveries::class)
        ->filterTable('target', DeliveryTarget::MetaConversions->value)
        ->assertCanSeeTableRecords([$delivery])
        ->assertSee('Meta conversions');
    Livewire::test(ViewOutboundDelivery::class, ['record' => $delivery->getRouteKey()])
        ->assertOk()
        ->assertSee(['conversion.qualified', 'Not sent: the person no longer agrees to sharing with ad platforms.']);
});

it('shows what Google Ads made of a conversion, and lets one it refused be sent again', function () {
    $this->actingAs(User::factory()->role(UserRole::Operations)->create());
    $conversion = fn (string $key, ConversionResult $result, ?string $detail): OutboundDelivery => OutboundDelivery::factory()->create([
        'target' => DeliveryTarget::GoogleAdsConversions,
        'event' => 'conversion.qualified',
        'idempotency_key' => $key,
        'status' => DeliveryStatus::Delivered,
        'completed_at' => now()->subHour(),
        'result' => $result,
        'result_detail' => $detail,
        'result_at' => now(),
    ]);
    $refused = $conversion('conversion:7:41:qualified', ConversionResult::Refused, 'Google refused it: no ad click matches the details sent (CLICK_NOT_FOUND).');
    $accepted = $conversion('conversion:7:42:qualified', ConversionResult::Accepted, null);

    Livewire::test(ViewOutboundDelivery::class, ['record' => $refused->getRouteKey()])
        ->assertSee(['Platform result', 'Refused', 'Google refused it: no ad click matches the details sent (CLICK_NOT_FOUND).']);
    Livewire::test(ListOutboundDeliveries::class)
        ->filterTable('result', [ConversionResult::Refused->value])
        ->assertCanSeeTableRecords([$refused])
        ->assertCanNotSeeTableRecords([$accepted])
        ->removeTableFilters()
        ->assertActionHidden(TestAction::make('retry')->table($accepted))
        ->callAction(TestAction::make('retry')->table($refused))
        ->assertHasNoActionErrors();

    expect($refused->fresh())->status->toBe(DeliveryStatus::Retrying)->result->toBeNull();
});

it('has no platform result to show for a lead sent to the LMS', function () {
    $this->actingAs(User::factory()->role(UserRole::Operations)->create());
    $delivery = OutboundDelivery::factory()->create(['status' => DeliveryStatus::Delivered]);

    Livewire::test(ViewOutboundDelivery::class, ['record' => $delivery->getRouteKey()])
        ->assertOk()
        ->assertDontSee('Platform result');
});

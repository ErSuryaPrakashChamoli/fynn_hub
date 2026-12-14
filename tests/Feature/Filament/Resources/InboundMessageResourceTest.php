<?php

use App\Enums\InboundChannel;
use App\Enums\InboundStatus;
use App\Enums\UserRole;
use App\Filament\Resources\InboundMessages\Pages\ListInboundMessages;
use App\Filament\Resources\InboundMessages\Pages\ViewInboundMessage;
use App\Models\AuditLog;
use App\Models\InboundMessage;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

function failedWebsiteMessage(array $attributes = []): InboundMessage
{
    $source = LeadSource::query()->where('code', LeadSource::Website)->first() ?? LeadSource::factory()->website()->create();

    return InboundMessage::factory()->create([
        'channel' => InboundChannel::Website,
        'lead_source_id' => $source->id,
        'external_id' => 'fynnedge:enquiry:01JF4Q8Z3K7M2N5P6R8S9T0V1W',
        'body' => json_encode(jsonFixture('website/enquiry')),
        'status' => InboundStatus::Failed,
        'status_reason' => 'QueryException: Deadlock found',
        ...$attributes,
    ]);
}

it('replays a failed website request into a lead and audits the replay', function () {
    $user = User::factory()->role(UserRole::IntegrationAdmin)->create();
    $this->actingAs($user);
    $message = failedWebsiteMessage();

    Livewire::test(ListInboundMessages::class)
        ->callAction(TestAction::make('replay')->table($message))
        ->assertHasNoActionErrors();

    $message->refresh();
    $lead = Lead::query()->sole();

    expect($message->status)->toBe(InboundStatus::Processed)
        ->and($message->lead_id)->toBe($lead->id)
        ->and($lead->website_lead_id)->toBe('fynnedge:enquiry:01JF4Q8Z3K7M2N5P6R8S9T0V1W')
        ->and(AuditLog::query()->where('action', 'inbound.replayed')->value('user_id'))->toBe($user->id);
});

it('does not create a second lead when the same request is replayed again', function () {
    $this->actingAs(User::factory()->role(UserRole::IntegrationAdmin)->create());
    $first = failedWebsiteMessage();

    Livewire::test(ListInboundMessages::class)->callAction(TestAction::make('replay')->table($first));

    $second = failedWebsiteMessage(['idempotency_key' => 'retry-2', 'external_id' => null]);
    Livewire::test(ListInboundMessages::class)->callAction(TestAction::make('replay')->table($second));

    expect(Lead::query()->count())->toBe(1)
        ->and($second->refresh()->status)->toBe(InboundStatus::Processed)
        ->and($second->lead_id)->toBe($first->refresh()->lead_id);
});

it('does not offer to replay a processed or pruned message', function () {
    $this->actingAs(User::factory()->role(UserRole::IntegrationAdmin)->create());
    $processed = failedWebsiteMessage(['status' => InboundStatus::Processed]);
    $pruned = failedWebsiteMessage(['external_id' => 'other', 'body' => null, 'body_pruned_at' => now()]);

    Livewire::test(ListInboundMessages::class)
        ->assertActionHidden(TestAction::make('replay')->table($processed))
        ->assertActionHidden(TestAction::make('replay')->table($pruned));
});

it('does not let an auditor replay messages', function () {
    $this->actingAs(User::factory()->role(UserRole::Auditor)->create());
    $message = failedWebsiteMessage();

    Livewire::test(ListInboundMessages::class)
        ->assertActionHidden(TestAction::make('replay')->table($message));
});

it('shows a request body only to roles that may see contact details, and audits it', function () {
    $message = failedWebsiteMessage();

    $this->actingAs(User::factory()->role(UserRole::IntegrationAdmin)->create());
    Livewire::test(ViewInboundMessage::class, ['record' => $message->getRouteKey()])
        ->assertActionHidden('viewBody');

    $this->actingAs(User::factory()->admin()->create());
    Livewire::test(ViewInboundMessage::class, ['record' => $message->getRouteKey()])
        ->mountAction('viewBody')
        ->assertMountedActionModalSee('Asha Verma');

    expect(AuditLog::query()->where('action', 'inbound.body_viewed')->count())->toBe(1);
});

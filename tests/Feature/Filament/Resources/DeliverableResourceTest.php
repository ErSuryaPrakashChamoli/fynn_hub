<?php

use App\Enums\DeliverableStatus;
use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Filament\Resources\Deliverables\Pages\CreateDeliverable;
use App\Filament\Resources\Deliverables\Pages\ListDeliverables;
use App\Filament\Resources\Deliverables\Pages\ViewDeliverable;
use App\Filament\Resources\ServiceAgreements\Pages\ViewServiceAgreement;
use App\Filament\Resources\Workspaces\Pages\ViewWorkspace;
use App\Filament\Resources\Workspaces\RelationManagers\AgreementsRelationManager;
use App\Filament\Resources\Workspaces\RelationManagers\DeliverablesRelationManager;
use App\Models\Deliverable;
use App\Models\Membership;
use App\Models\ServiceAgreement;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    $this->manager = User::factory()->role(UserRole::AccountManager)->create();
    $this->designer = User::factory()->role(UserRole::Operations)->create();
    $this->workspace = Workspace::factory()->create(['account_manager_user_id' => $this->manager->id]);
    $this->otherWorkspace = Workspace::factory()->create();
    $this->client = User::factory()->role(UserRole::Client, $this->organization, WorkspaceAccess::Selected)->create();
    Membership::query()->where('user_id', $this->client->id)->sole()->workspaces()->sync([$this->workspace->id]);
});

it('adds extra work for a client and assigns it', function () {
    $this->actingAs($this->manager);

    Livewire::test(CreateDeliverable::class)
        ->fillForm([
            'workspace_id' => $this->workspace->id,
            'kind' => 'video',
            'title' => 'Launch reel',
            'period' => now()->format('Y-m'),
            'estimated_hours' => 7.5,
            'assigned_to_user_id' => $this->designer->id,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Deliverable::query()->sole())
        ->estimated_hours->toBe('7.50')
        ->service_agreement_id->toBeNull()
        ->assigned_to_user_id->toBe($this->designer->id)
        ->status->toBe(DeliverableStatus::Assigned);
});

it('refuses another client\'s agreement and a client user as assignee', function (Closure $data, string $field) {
    $this->actingAs($this->manager);

    Livewire::test(CreateDeliverable::class)
        ->fillForm([
            'workspace_id' => $this->workspace->id,
            'kind' => 'video',
            'title' => 'Launch reel',
            'period' => now()->format('Y-m'),
            ...$data(),
        ])
        ->call('create')
        ->assertHasFormErrors([$field]);

    expect(Deliverable::query()->withoutGlobalScopes()->count())->toBe(0);
})->with([
    'agreement of another client' => [fn () => ['service_agreement_id' => ServiceAgreement::factory()->create(['workspace_id' => test()->otherWorkspace->id])->id], 'service_agreement_id'],
    'client user as assignee' => [fn () => ['assigned_to_user_id' => test()->client->id], 'assigned_to_user_id'],
]);

it('lets the client approve their work or ask for changes, and nothing more', function () {
    $ready = Deliverable::factory()->status(DeliverableStatus::Completed)->create(['workspace_id' => $this->workspace->id, 'assigned_to_user_id' => $this->designer->id]);
    $theirs = Deliverable::factory()->status(DeliverableStatus::Completed)->create(['workspace_id' => $this->otherWorkspace->id]);
    $this->actingAs($this->client);
    TenantContext::restrictToWorkspaces([$this->workspace->id]);

    Livewire::test(ListDeliverables::class)
        ->assertCanSeeTableRecords([$ready])
        ->assertCanNotSeeTableRecords([$theirs]);

    Livewire::test(ViewDeliverable::class, ['record' => $ready->getRouteKey()])
        ->assertActionHidden('cancel')
        ->assertActionHidden('assign')
        ->assertActionHidden('edit')
        ->callAction('requestRevision', data: ['feedback' => 'Use the new logo']);

    expect($ready->fresh())->status->toBe(DeliverableStatus::InProgress)->last_feedback->toBe('Use the new logo');
    $this->get(route('filament.admin.resources.deliverables.view', ['record' => $theirs]))->assertNotFound();
});

it('moves work through the workflow from the record page', function () {
    $deliverable = Deliverable::factory()->create(['workspace_id' => $this->workspace->id]);
    $this->actingAs($this->manager);

    Livewire::test(ViewDeliverable::class, ['record' => $deliverable->getRouteKey()])
        ->assertActionHidden('approve')
        ->callAction('assign', data: ['assigned_to_user_id' => $this->designer->id])
        ->callAction('start')
        ->callAction('complete')
        ->callAction('approve')
        ->callAction('publish', data: ['url' => 'https://example.test/reel']);

    expect($deliverable->fresh())->status->toBe(DeliverableStatus::Published)->approved_by_user_id->toBe($this->manager->id);
});

it('shows a client\'s services and deliverables on its profile and agreement', function () {
    $agreement = ServiceAgreement::factory()->create(['workspace_id' => $this->workspace->id]);
    $deliverable = Deliverable::factory()->create(['workspace_id' => $this->workspace->id, 'service_agreement_id' => $agreement->id]);
    $extra = Deliverable::factory()->create(['workspace_id' => $this->workspace->id]);
    $this->actingAs($this->manager);

    Livewire::test(AgreementsRelationManager::class, ['ownerRecord' => $this->workspace, 'pageClass' => ViewWorkspace::class])
        ->assertCanSeeTableRecords([$agreement]);
    Livewire::test(DeliverablesRelationManager::class, ['ownerRecord' => $this->workspace, 'pageClass' => ViewWorkspace::class])
        ->assertCanSeeTableRecords([$deliverable, $extra]);
    Livewire::test(DeliverablesRelationManager::class, ['ownerRecord' => $agreement, 'pageClass' => ViewServiceAgreement::class])
        ->assertCanSeeTableRecords([$deliverable])
        ->assertCanNotSeeTableRecords([$extra]);

    $this->get(route('filament.admin.resources.workspaces.view', ['record' => $this->workspace]))->assertOk()->assertSee('0 of 4 delivered');
});

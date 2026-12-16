<?php

use App\Enums\RequestStatus;
use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Filament\Resources\ClientRequests\Pages\CreateClientRequest;
use App\Filament\Resources\ClientRequests\Pages\ListClientRequests;
use App\Filament\Resources\ClientRequests\Pages\ViewClientRequest;
use App\Filament\Resources\ClientRequests\RelationManagers\CommentsRelationManager;
use App\Models\ClientRequest;
use App\Models\Membership;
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
    $this->workspace = Workspace::factory()->create(['account_manager_user_id' => $this->manager->id]);
    $this->otherWorkspace = Workspace::factory()->create();
    $this->client = User::factory()->role(UserRole::Client, $this->organization, WorkspaceAccess::Selected)->create();
    Membership::query()->where('user_id', $this->client->id)->sole()->workspaces()->sync([$this->workspace->id]);
});

/**
 * Act as the client user, limited to their workspace as the panel would.
 */
function actingAsClientUser(): void
{
    test()->actingAs(test()->client);
    TenantContext::restrictToWorkspaces([test()->workspace->id]);
}

it('lets a client user raise a request for their workspace', function () {
    actingAsClientUser();

    Livewire::test(CreateClientRequest::class)
        ->fillForm([
            'workspace_id' => $this->workspace->id,
            'category' => 'issue',
            'priority' => 'high',
            'subject' => 'Leads stopped arriving',
            'description' => 'No leads since this morning.',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(ClientRequest::query()->sole())
        ->workspace_id->toBe($this->workspace->id)
        ->raised_by_user_id->toBe($this->client->id)
        ->assigned_to_user_id->toBe($this->manager->id);
});

it('refuses a request for a workspace the client user cannot see', function () {
    actingAsClientUser();

    Livewire::test(CreateClientRequest::class)
        ->fillForm([
            'workspace_id' => $this->otherWorkspace->id,
            'category' => 'issue',
            'priority' => 'normal',
            'subject' => 'Not mine',
            'description' => 'Trying another client.',
        ])
        ->call('create')
        ->assertHasFormErrors(['workspace_id']);

    expect(ClientRequest::query()->withoutGlobalScopes()->count())->toBe(0);
});

it('shows a client user only their requests and none of the agency\'s internal notes', function () {
    $mine = ClientRequest::factory()->create(['workspace_id' => $this->workspace->id]);
    $theirs = ClientRequest::factory()->create(['workspace_id' => $this->otherWorkspace->id]);
    $public = $mine->comments()->create(['user_id' => $this->manager->id, 'body' => 'Working on it', 'is_internal' => false]);
    $internal = $mine->comments()->create(['user_id' => $this->manager->id, 'body' => 'Client is upset', 'is_internal' => true]);
    actingAsClientUser();

    Livewire::test(ListClientRequests::class)
        ->assertCanSeeTableRecords([$mine])
        ->assertCanNotSeeTableRecords([$theirs]);

    Livewire::test(CommentsRelationManager::class, ['ownerRecord' => $mine, 'pageClass' => ViewClientRequest::class])
        ->assertCanSeeTableRecords([$public])
        ->assertCanNotSeeTableRecords([$internal]);

    $this->get(route('filament.admin.resources.client-requests.view', ['record' => $theirs]))->assertNotFound();
});

it('lets the client reply, escalate and accept a resolution, but only the agency changes the status', function () {
    $request = ClientRequest::factory()->create(['workspace_id' => $this->workspace->id, 'raised_by_user_id' => $this->client->id]);
    actingAsClientUser();

    Livewire::test(ViewClientRequest::class, ['record' => $request->getRouteKey()])
        ->assertActionHidden('changeStatus')
        ->callAction('reply', data: ['body' => 'Any update?', 'internal' => true])
        ->callAction('escalate', data: ['reason' => 'The campaign starts tomorrow']);

    expect($request->fresh()->escalated_at)->not->toBeNull()
        ->and($request->comments()->sole()->is_internal)->toBeFalse();

    TenantContext::restrictToWorkspaces(null);
    $this->actingAs($this->manager);
    Livewire::test(ViewClientRequest::class, ['record' => $request->getRouteKey()])
        ->callAction('changeStatus', data: ['status' => 'resolved', 'note' => 'Fixed the form.']);

    actingAsClientUser();
    Livewire::test(ViewClientRequest::class, ['record' => $request->getRouteKey()])
        ->callAction('acceptResolution');

    expect($request->fresh()->status)->toBe(RequestStatus::Closed);
});

it('filters the requests still waiting for a first answer past the agreed response time', function () {
    $this->actingAs($this->manager);
    $late = ClientRequest::factory()->create(['workspace_id' => $this->workspace->id, 'subject' => 'Late answer', 'respond_by_at' => now()->subHour()]);
    $answered = ClientRequest::factory()->create(['workspace_id' => $this->workspace->id, 'subject' => 'Answered', 'respond_by_at' => now()->subHour(), 'first_response_at' => now()->subHours(2)]);
    $inTime = ClientRequest::factory()->create(['workspace_id' => $this->workspace->id, 'subject' => 'Still in time', 'respond_by_at' => now()->addHour()]);

    Livewire::test(ListClientRequests::class)
        ->filterTable('response_overdue')
        ->assertCanSeeTableRecords([$late])
        ->assertCanNotSeeTableRecords([$answered, $inTime]);
});

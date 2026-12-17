<?php

use App\Enums\ProjectStatus;
use App\Enums\TaskStatus;
use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Filament\Resources\Projects\Pages\CreateProject;
use App\Filament\Resources\Projects\Pages\ListProjects;
use App\Filament\Resources\Projects\Pages\ViewProject;
use App\Filament\Resources\Projects\RelationManagers\MilestonesRelationManager;
use App\Filament\Resources\Projects\RelationManagers\TasksRelationManager;
use App\Models\Invoice;
use App\Models\Project;
use App\Models\ProjectMilestone;
use App\Models\ProjectTask;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Tenancy\TenantContext;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    $this->owner = User::factory()->role(UserRole::Owner)->create();
    $this->actingAs($this->owner);
    $this->client = Workspace::factory()->create(['name' => 'Sunrise Foods']);
});

it('plans a project for a client and opens it', function () {
    Livewire::test(CreateProject::class)
        ->fillForm([
            'workspace_id' => $this->client->id,
            'name' => 'Festive campaign',
            'starts_on' => '2027-01-04',
            'due_on' => '2027-02-15',
            'budget' => 250000,
            'currency' => 'INR',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $project = Project::query()->sole();

    expect($project->status)->toBe(ProjectStatus::Planned)
        ->and($project->workspace_id)->toBe($this->client->id);
});

it('refuses a project for a client of another organization', function () {
    $project = Project::factory()->make(['workspace_id' => 999999]);

    expect(fn () => $project->save())->toThrow(ValidationException::class, 'Choose one of your clients');
});

it('moves a project through its life from its page', function () {
    $project = Project::factory()->status(ProjectStatus::Planned)->create(['workspace_id' => $this->client->id]);

    Livewire::test(ViewProject::class, ['record' => $project->getRouteKey()])
        ->callAction('start')
        ->assertActionHidden('start')
        ->callAction('complete');

    expect($project->refresh()->status)->toBe(ProjectStatus::Completed);
});

it('adds an assigned task, works it and lists it as overdue when late', function () {
    $project = Project::factory()->create(['workspace_id' => $this->client->id]);
    $designer = User::factory()->role(UserRole::Operations)->create(['name' => 'Dia']);

    Livewire::test(TasksRelationManager::class, ['ownerRecord' => $project, 'pageClass' => ViewProject::class])
        ->callAction(TestAction::make('create')->table(), [
            'title' => 'Homepage design',
            'assignee_user_id' => $designer->id,
            'due_on' => now()->subDay()->toDateString(),
        ])
        ->assertHasNoActionErrors();

    $task = ProjectTask::query()->sole();

    expect($task->assignee_user_id)->toBe($designer->id)
        ->and($task->isOverdue())->toBeTrue();

    Livewire::test(TasksRelationManager::class, ['ownerRecord' => $project, 'pageClass' => ViewProject::class])
        ->callAction(TestAction::make('done')->table($task));

    expect($task->refresh()->status)->toBe(TaskStatus::Done)
        ->and($task->isOverdue())->toBeFalse();
});

it('invoices a reached milestone from the project page', function () {
    $project = Project::factory()->create(['workspace_id' => $this->client->id]);
    $milestone = ProjectMilestone::factory()->create(['project_id' => $project->id, 'amount' => '40000']);

    Livewire::test(MilestonesRelationManager::class, ['ownerRecord' => $project, 'pageClass' => ViewProject::class])
        ->assertActionHidden(TestAction::make('invoice')->table($milestone))
        ->callAction(TestAction::make('complete')->table($milestone))
        ->callAction(TestAction::make('invoice')->table($milestone))
        ->assertNotified('Draft invoice created');

    expect(Invoice::query()->sole()->workspace_id)->toBe($this->client->id);
});

it('does not offer invoicing to members who do not manage finance', function () {
    $operations = User::factory()->role(UserRole::Operations)->create();
    $project = Project::factory()->create(['workspace_id' => $this->client->id]);
    $milestone = ProjectMilestone::factory()->completed()->create(['project_id' => $project->id]);

    $this->actingAs($operations);

    Livewire::test(MilestonesRelationManager::class, ['ownerRecord' => $project, 'pageClass' => ViewProject::class])
        ->assertActionHidden(TestAction::make('invoice')->table($milestone));
});

it('shows client users their own projects and milestones, but not the tasks', function () {
    $mine = Project::factory()->create(['workspace_id' => $this->client->id, 'name' => 'Our rebuild']);
    Project::factory()->create(['name' => 'Someone else\'s']);
    $clientUser = User::factory()->role(UserRole::Client, access: WorkspaceAccess::Selected)->create();
    $clientUser->currentMembership()->workspaces()->sync([$this->client->id]);

    $this->actingAs($clientUser);

    $this->get(route('filament.admin.resources.projects.index'))
        ->assertOk()
        ->assertSee('Our rebuild')
        ->assertDontSee('Someone else');

    TenantContext::restrictToWorkspaces([$this->client->id]);

    Livewire::test(ListProjects::class)
        ->assertCanSeeTableRecords([$mine])
        ->assertCountTableRecords(1);

    expect(TasksRelationManager::canViewForRecord($mine, ViewProject::class))->toBeFalse()
        ->and(MilestonesRelationManager::canViewForRecord($mine, ViewProject::class))->toBeTrue();

    $this->get(route('filament.admin.resources.projects.create'))->assertForbidden();
});

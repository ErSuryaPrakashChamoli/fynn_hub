<?php

use App\Enums\Plan;
use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Filament\Pages\Profitability;
use App\Filament\Pages\TeamCosts;
use App\Filament\Pages\Utilisation;
use App\Filament\Resources\TimeEntries\Pages\ManageTimeEntries;
use App\Filament\Resources\TimeEntries\TimeEntryResource;
use App\Models\Department;
use App\Models\Invoice;
use App\Models\Membership;
use App\Models\TimeEntry;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 11:00', 'Asia/Kolkata'));
    $this->client = Workspace::factory()->create(['name' => 'Acme Housing Finance']);
    $this->operator = User::factory()->role(UserRole::Operations)->create(['name' => 'Ops Person']);
});

it('reads time as hours and minutes or as hours', function (string $typed, int $minutes) {
    expect(TimeEntryResource::minutes($typed))->toBe($minutes);
})->with([
    ['1:30', 90],
    ['0:05', 5],
    ['1.5', 90],
    ['2,25', 135],
    ['8', 480],
    ['', 0],
]);

it('logs a member\'s own time from the timesheet', function () {
    $this->actingAs($this->operator);

    Livewire::test(ManageTimeEntries::class)
        ->callAction('create', data: ['worked_on' => '2026-12-15', 'duration' => '1:45', 'workspace_id' => $this->client->id, 'description' => 'Campaign set-up', 'billable' => true])
        ->assertHasNoActionErrors();

    expect(TimeEntry::query()->sole())->user_id->toBe($this->operator->id)->minutes->toBe(105)->workspace_id->toBe($this->client->id)->billable->toBeTrue();
});

it('shows the tracker\'s refusal and saves nothing', function () {
    $this->actingAs($this->operator);
    TimeEntry::factory()->create(['user_id' => $this->operator->id, 'worked_on' => '2026-12-15', 'minutes' => 1400]);

    Livewire::test(ManageTimeEntries::class)
        ->callAction('create', data: ['worked_on' => '2026-12-15', 'duration' => '1:00'])
        ->assertNotified('Not saved');

    expect(TimeEntry::query()->count())->toBe(1);
});

it('shows members their own time, and finance viewers the whole team\'s', function () {
    $own = TimeEntry::factory()->create(['user_id' => $this->operator->id]);
    $colleagues = TimeEntry::factory()->create(['user_id' => User::factory()->role(UserRole::AccountManager)->create()->id]);

    $this->actingAs($this->operator);
    Livewire::test(ManageTimeEntries::class)
        ->assertCanSeeTableRecords([$own])
        ->assertCanNotSeeTableRecords([$colleagues])
        ->assertTableColumnHidden('user.name')
        ->assertTableActionVisible('edit', $own)
        ->assertActionVisible('create');
    expect($this->operator->can('view', $own))->toBeTrue()
        ->and($this->operator->can('view', $colleagues))->toBeFalse();

    $this->actingAs(User::factory()->role(UserRole::Auditor)->create());
    Livewire::test(ManageTimeEntries::class)
        ->assertCanSeeTableRecords([$own, $colleagues])
        ->assertTableActionHidden('edit', $own)
        ->assertActionHidden('create');
});

it('shows a finance viewer limited to some clients the team\'s time on those clients only', function () {
    $viewer = User::factory()->role(UserRole::AccountManager, $this->organization, WorkspaceAccess::Selected)->create();
    Membership::query()->where('user_id', $viewer->id)->sole()->workspaces()->sync([$this->client->id]);
    $own = TimeEntry::factory()->create(['user_id' => $viewer->id]);
    $onTheirClient = TimeEntry::factory()->forClient($this->client->id)->create(['user_id' => $this->operator->id]);
    $onAnotherClient = TimeEntry::factory()->forClient(Workspace::factory()->create()->id)->create(['user_id' => $this->operator->id]);
    $forTheOrganization = TimeEntry::factory()->create(['user_id' => $this->operator->id]);
    $this->actingAs($viewer);
    TenantContext::restrictToWorkspaces([$this->client->id]);

    Livewire::test(ManageTimeEntries::class)
        ->assertCanSeeTableRecords([$own, $onTheirClient])
        ->assertCanNotSeeTableRecords([$onAnotherClient, $forTheOrganization]);
});

it('lets finance managers correct anyone\'s time, keeping it the member\'s and within their day', function () {
    $entry = TimeEntry::factory()->create(['user_id' => $this->operator->id, 'worked_on' => '2026-12-14', 'minutes' => 60]);
    TimeEntry::factory()->create(['user_id' => $this->operator->id, 'worked_on' => '2026-12-14', 'minutes' => 1300]);
    $this->actingAs(User::factory()->role(UserRole::Admin)->create());

    Livewire::test(ManageTimeEntries::class)
        ->assertTableActionVisible('edit', $entry)
        ->callTableAction('edit', $entry, data: ['worked_on' => '2026-12-14', 'duration' => '3:00'])
        ->assertNotified('Not saved');
    Livewire::test(ManageTimeEntries::class)
        ->callTableAction('edit', $entry, data: ['worked_on' => '2026-12-14', 'duration' => '2:00'])
        ->assertHasNoTableActionErrors();

    expect($entry->fresh())->minutes->toBe(120)->user_id->toBe($this->operator->id);
});

it('keeps the timesheet from client users', function () {
    $this->actingAs(User::factory()->role(UserRole::Client)->create())
        ->get(route('filament.admin.resources.time-entries.index'))
        ->assertForbidden();
});

it('sets a member\'s cost and capacity, and costs their earlier time', function () {
    $this->actingAs(User::factory()->role(UserRole::Owner)->create());
    $entry = TimeEntry::factory()->create(['user_id' => $this->operator->id]);
    $membership = Membership::query()->where('user_id', $this->operator->id)->sole();
    $clientUser = Membership::query()->where('user_id', User::factory()->role(UserRole::Client)->create()->id)->sole();

    Livewire::test(TeamCosts::class)
        ->assertCanSeeTableRecords([$membership])
        ->assertCanNotSeeTableRecords([$clientUser])
        ->assertTableActionHidden('costEarlier', $membership)
        ->callTableAction('edit', $membership, data: ['hourly_cost' => 650, 'weekly_capacity_hours' => 30])
        ->assertNotified('Saved')
        ->callTableAction('costEarlier', $membership)
        ->assertNotified('1 time entries costed');

    expect($membership->fresh())->hourly_cost->toBe('650.00')->weekly_capacity_hours->toBe('30.00')
        ->and($entry->fresh()->hourly_cost)->toBe('650.00');
});

it('shows profitability and utilisation for the chosen month', function () {
    $this->actingAs(User::factory()->role(UserRole::Admin)->create());
    Invoice::factory()->create(['workspace_id' => $this->client->id, 'status' => 'issued', 'number' => 'INV/1', 'issue_date' => '2026-11-10', 'subtotal' => 40000, 'total' => 47200]);
    TimeEntry::factory()->forClient($this->client->id, 600)->create(['user_id' => $this->operator->id, 'worked_on' => '2026-11-12', 'minutes' => 600]);

    Livewire::test(Profitability::class)
        ->assertSee('December 2026')
        ->fillForm(['month' => '2026-11'])
        ->assertSee(['November 2026', 'Acme Housing Finance', '₹40,000.00', '₹6,000.00', '₹34,000.00', '85.0%', 'By service', 'Not tied to a service', 'Projects to date']);

    Livewire::test(Utilisation::class)
        ->fillForm(['month' => '2026-11'])
        ->assertSee(['Ops Person', '168:00', '10:00', '6.0%'])
        ->assertDontSee('By department');

    Membership::query()->where('user_id', $this->operator->id)->update(['department_id' => Department::factory()->create(['name' => 'Operations team'])->id]);

    Livewire::test(Utilisation::class)
        ->fillForm(['month' => '2026-11'])
        ->assertSee(['By department', 'Operations team', 'No department']);
});

it('opens the finance pages only on plans with finance', function () {
    $this->organization->update(['plan' => Plan::Business]);
    $this->actingAs(User::factory()->role(UserRole::Owner)->create());

    $this->get(route('filament.admin.pages.profitability'))->assertForbidden();
    $this->get(route('filament.admin.pages.utilisation'))->assertForbidden();
    $this->get(route('filament.admin.pages.team-costs'))->assertForbidden();
});

<?php

use App\Enums\DeliverableStatus;
use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Filament\Pages\ClientPortal;
use App\Filament\Pages\DeliveryDashboard;
use App\Models\Deliverable;
use App\Models\Department;
use App\Models\Membership;
use App\Models\ServiceAgreement;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->workspace = Workspace::factory()->create(['name' => 'Acme Housing Finance']);
    ServiceAgreement::factory()->create(['workspace_id' => $this->workspace->id]);
    Deliverable::factory()->status(DeliverableStatus::Completed)->create(['workspace_id' => $this->workspace->id]);
});

it('shows each client\'s month and exports it', function () {
    $this->actingAs(User::factory()->role(UserRole::Owner)->create());

    Livewire::test(DeliveryDashboard::class)
        ->assertSee(['Acme Housing Finance', 'Workload against capacity'])
        ->assertDontSee('Workload by department')
        ->callAction('export')
        ->assertFileDownloaded('fynnhub-delivery-'.now()->format('Y-m').'.csv');
});

it('shows the client what awaits their approval this month', function () {
    $client = User::factory()->role(UserRole::Client, $this->organization, WorkspaceAccess::Selected)->create();
    Membership::query()->where('user_id', $client->id)->sole()->workspaces()->sync([$this->workspace->id]);
    $this->actingAs($client);
    TenantContext::restrictToWorkspaces([$this->workspace->id]);

    Livewire::test(ClientPortal::class)
        ->assertSee('Awaiting your approval')
        ->assertSee('1, review now');
});

it('totals the workload by department once the organization has departments', function () {
    $owner = User::factory()->role(UserRole::Owner)->create();
    Membership::query()->where('user_id', $owner->id)->update(['department_id' => Department::factory()->create(['name' => 'Production'])->id]);
    User::factory()->role(UserRole::Operations)->create();
    $this->actingAs($owner);

    Livewire::test(DeliveryDashboard::class)
        ->assertSee(['Workload by department', 'Production', 'No department']);
});

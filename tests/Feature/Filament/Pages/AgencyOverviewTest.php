<?php

use App\Enums\AgreementStatus;
use App\Enums\InvoiceStatus;
use App\Enums\Permission;
use App\Enums\Plan;
use App\Enums\UserRole;
use App\Filament\Pages\AgencyOverview;
use App\Filament\Pages\ClientStatements;
use App\Models\CustomRole;
use App\Models\Department;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\Membership;
use App\Models\ServiceAgreement;
use App\Models\User;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-17 11:00', 'Asia/Kolkata'));
    $this->client = Workspace::factory()->create(['name' => 'Acme Housing Finance']);
    ServiceAgreement::factory()->create(['workspace_id' => $this->client->id, 'status' => AgreementStatus::Active, 'starts_on' => '2025-06-01']);
    Invoice::factory()->create(['workspace_id' => $this->client->id, 'status' => InvoiceStatus::Issued, 'issue_date' => '2026-10-01', 'due_date' => '2026-10-16', 'subtotal' => 40000, 'total' => 47200]);
    Lead::factory()->delivered()->create(['workspace_id' => $this->client->id, 'received_at' => now()->subDays(40)]);
});

it('shows retention, what clients owe, waiting leads, delivery health and departments', function () {
    $owner = User::factory()->role(UserRole::Owner)->create();
    Membership::query()->where('user_id', $owner->id)->update(['department_id' => Department::factory()->create(['name' => 'Production'])->id]);
    $this->actingAs($owner);

    Livewire::test(AgencyOverview::class)
        ->assertSee(['Clients kept', '100.0%', 'What clients owe today', '₹47,200.00', '61–90 days', 'Leads waiting for an outcome', '31–90 days', 'Delivery health', 'On track', 'Time agreed against time logged', 'Departments', 'Production', 'Planned this week'])
        ->assertSee(ClientStatements::getUrl(['client' => $this->client->id, 'currency' => 'INR']));
});

it('leaves out what clients owe and the departments for members who do not see finance', function () {
    $role = CustomRole::factory()->create(['permissions' => [Permission::ViewReports, Permission::ViewClients]]);
    $this->actingAs(User::factory()->customRole($role)->create());

    Livewire::test(AgencyOverview::class)
        ->assertSee(['Leads waiting for an outcome', 'Delivery health'])
        ->assertDontSee(['What clients owe today', '₹47,200.00', 'Time agreed against time logged', 'Planned this week']);
});

it('keeps client users out', function () {
    $this->actingAs(User::factory()->role(UserRole::Client)->create())
        ->get(AgencyOverview::getUrl())
        ->assertForbidden();
});

it('leaves out the sections the plan does not include', function () {
    $this->organization->update(['plan' => Plan::Business]);
    $this->actingAs(User::factory()->role(UserRole::Owner)->create());

    Livewire::test(AgencyOverview::class)
        ->assertSee('Leads waiting for an outcome')
        ->assertDontSee(['Clients kept', 'What clients owe today', 'Delivery health']);
});

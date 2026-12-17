<?php

use App\Enums\InvoiceStatus;
use App\Enums\Plan;
use App\Enums\UserRole;
use App\Filament\Pages\ClientStatements;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\User;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-17 11:00', 'Asia/Kolkata'));
    $this->client = Workspace::factory()->create(['name' => 'Acme Housing Finance']);
});

it('shows a client\'s statement with the running balance and what is owed by age', function () {
    $this->actingAs(User::factory()->role(UserRole::AccountManager)->create());
    $invoice = Invoice::factory()->create(['workspace_id' => $this->client->id, 'status' => InvoiceStatus::Issued, 'number' => 'FE/26-27/0042', 'issue_date' => '2026-10-01', 'due_date' => '2026-10-16', 'subtotal' => 40000, 'total' => 47200]);
    InvoicePayment::factory()->create(['invoice_id' => $invoice->id, 'amount' => 7200, 'received_on' => '2026-11-05', 'reference' => 'UTR 99812']);

    Livewire::test(ClientStatements::class)
        ->fillForm(['workspace_id' => $this->client->id, 'from' => '2026-11-01', 'to' => '2026-12-17', 'currency' => 'INR'])
        ->assertSee(['Statement of account: Acme Housing Finance', 'Balance brought forward', '₹47,200.00', 'UTR 99812', '₹7,200.00', '₹40,000.00', '61–90 days', 'FE/26-27/0042', '62']);
});

it('opens statements only to members who see finance, on plans with finance', function () {
    $this->actingAs(User::factory()->role(UserRole::Operations)->create());
    $this->get(route('filament.admin.pages.client-statements'))->assertForbidden();

    $this->organization->update(['plan' => Plan::Business]);
    $this->actingAs(User::factory()->role(UserRole::Owner)->create());
    $this->get(route('filament.admin.pages.client-statements'))->assertForbidden();
});

it('opens on the client and currency a link names', function () {
    $this->actingAs(User::factory()->role(UserRole::Owner)->create());
    $other = Workspace::factory()->create(['name' => 'Zeta Loans']);

    Livewire::withQueryParams(['client' => $other->id, 'currency' => 'USD'])
        ->test(ClientStatements::class)
        ->assertSet('filters.workspace_id', $other->id)
        ->assertSet('filters.currency', 'USD');

    Livewire::withQueryParams(['client' => 999_999, 'currency' => 'XYZ'])
        ->test(ClientStatements::class)
        ->assertSet('filters.currency', 'INR')
        ->assertNotSet('filters.workspace_id', 999_999);
});

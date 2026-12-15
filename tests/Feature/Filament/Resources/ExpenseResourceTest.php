<?php

use App\Enums\AssetScanStatus;
use App\Enums\ExpenseCategory;
use App\Enums\Plan;
use App\Enums\TaxMode;
use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Filament\Resources\Expenses\Pages\CreateExpense;
use App\Filament\Resources\Expenses\Pages\ListExpenses;
use App\Filament\Resources\Invoices\Pages\ViewInvoice;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Membership;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 11:00', 'Asia/Kolkata'));
    $this->organization->forceFill(['settings' => ['billing' => ['legal_name' => 'FynnEdge Marketing LLP', 'address' => 'Pune', 'tax_mode' => TaxMode::Gst->value, 'tax_id' => '27AAPFU0939F1ZV', 'state_code' => '27', 'default_tax_rate' => 18]]])->save();
    $this->client = Workspace::factory()->create(['name' => 'Acme Housing Finance']);
    $this->admin = User::factory()->role(UserRole::Admin)->create();
});

it('records an expense for a client with its receipt', function () {
    Storage::fake('local');
    $this->actingAs($this->admin);

    Livewire::test(CreateExpense::class)
        ->fillForm([
            'workspace_id' => $this->client->id,
            'category' => ExpenseCategory::Production->value,
            'description' => 'Product shoot',
            'vendor' => 'Studio Nine',
            'spent_on' => '2026-12-10',
            'currency' => 'INR',
            'amount' => 11800,
            'tax_amount' => 1800,
            'billable' => true,
            'receipt_path' => UploadedFile::fake()->create('studio-nine.pdf', 120, 'application/pdf'),
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $expense = Expense::query()->sole();
    expect($expense)->workspace_id->toBe($this->client->id)->billable->toBeTrue()->amount->toBe('11800.00')->tax_amount->toBe('1800.00')
        ->receipt_disk->toBe('local')->receipt_name->toBe('studio-nine.pdf')->created_by_user_id->toBe($this->admin->id)
        ->receipt_scan_status->toBe(AssetScanStatus::NotScanned)
        ->and($expense->receipt_path)->toStartWith('expense-receipts/'.$this->organization->id.'/');

    Storage::disk('local')->assertExists($expense->receipt_path);
});

it('serves a receipt from the list only once its malware scan passes', function () {
    Storage::fake('local');
    $this->actingAs($this->admin);
    Storage::disk('local')->put('expense-receipts/1/shoot.pdf', '%PDF-1.4 receipt');
    Queue::fake();
    $scanning = Expense::factory()->create(['receipt_path' => 'expense-receipts/1/shoot.pdf', 'receipt_name' => 'shoot.pdf']);
    $infected = Expense::factory()->create(['receipt_path' => 'expense-receipts/1/infected.pdf']);
    $infected->forceFill(['receipt_scan_status' => AssetScanStatus::Infected])->saveQuietly();

    $list = Livewire::test(ListExpenses::class)
        ->assertTableActionVisible('receipt', $scanning)
        ->assertTableActionHidden('receipt', $infected)
        ->callTableAction('receipt', $scanning)
        ->assertNotified('Not available')
        ->assertNoFileDownloaded();

    $scanning->forceFill(['receipt_scan_status' => AssetScanStatus::Clean])->saveQuietly();

    $list->callTableAction('receipt', $scanning)->assertFileDownloaded('shoot.pdf');
});

it('never makes the organization\'s own expense billable, nor claims back more tax than was paid', function () {
    $this->actingAs($this->admin);

    Livewire::test(CreateExpense::class)
        ->fillForm(['category' => ExpenseCategory::Software->value, 'description' => 'Design software', 'spent_on' => '2026-12-01', 'currency' => 'INR', 'amount' => 1180, 'tax_amount' => 2000])
        ->call('create')
        ->assertHasFormErrors(['tax_amount' => 'lte']);

    Livewire::test(CreateExpense::class)
        ->fillForm(['category' => ExpenseCategory::Software->value, 'description' => 'Design software', 'spent_on' => '2026-12-01', 'currency' => 'INR', 'amount' => 1180, 'tax_amount' => 180, 'billable' => true])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Expense::query()->sole())->workspace_id->toBeNull()->billable->toBeFalse();
});

it('adds the client\'s billable expenses to a draft invoice from the invoice', function () {
    $this->actingAs($this->admin);
    $expense = Expense::factory()->billableTo($this->client->id)->create(['description' => 'Product shoot', 'amount' => 11800, 'tax_amount' => 1800]);
    $draft = Invoice::factory()->create(['workspace_id' => $this->client->id, 'tax_mode' => TaxMode::Gst, 'place_of_supply' => '27']);
    $otherClientsDraft = Invoice::factory()->create(['workspace_id' => Workspace::factory()->create()->id]);

    Livewire::test(ViewInvoice::class, ['record' => $otherClientsDraft->id])->assertActionHidden('addExpenses');

    Livewire::test(ViewInvoice::class, ['record' => $draft->id])
        ->assertActionVisible('addExpenses')
        ->callAction('addExpenses', data: ['expenses' => [$expense->id]])
        ->assertNotified('1 expense(s) added')
        ->assertActionHidden('addExpenses');

    expect($draft->fresh())->subtotal->toBe('10000.00')->total->toBe('11800.00')
        ->and($expense->fresh()->isBilled())->toBeTrue();
});

it('lets finance viewers see expenses but only finance managers record them', function () {
    $analyst = User::factory()->role(UserRole::Analyst)->create();
    $expense = Expense::factory()->create();

    $this->actingAs($analyst)->get(route('filament.admin.resources.expenses.index'))->assertOk();
    $this->actingAs($analyst)->get(route('filament.admin.resources.expenses.create'))->assertForbidden();
    $this->actingAs($analyst)->get(route('filament.admin.resources.expenses.edit', ['record' => $expense]))->assertForbidden();
});

it('shows a member limited to some clients only those clients\' expenses', function () {
    $manager = User::factory()->role(UserRole::Admin, $this->organization, WorkspaceAccess::Selected)->create();
    Membership::query()->where('user_id', $manager->id)->sole()->workspaces()->sync([$this->client->id]);
    $theirs = Expense::factory()->billableTo($this->client->id)->create();
    $overhead = Expense::factory()->create();
    $anotherClients = Expense::factory()->billableTo(Workspace::factory()->create()->id)->create();
    $this->actingAs($manager);
    TenantContext::restrictToWorkspaces([$this->client->id]);

    Livewire::test(ListExpenses::class)
        ->assertCanSeeTableRecords([$theirs])
        ->assertCanNotSeeTableRecords([$overhead, $anotherClients]);

    Livewire::test(CreateExpense::class)
        ->fillForm(['workspace_id' => $anotherClients->workspace_id, 'category' => ExpenseCategory::Travel->value, 'description' => 'Client visit', 'spent_on' => '2026-12-01', 'currency' => 'INR', 'amount' => 500])
        ->call('create')
        ->assertHasFormErrors(['workspace_id']);

    expect(Expense::query()->count())->toBe(3);
});

it('opens expenses only on plans with finance', function () {
    $this->organization->update(['plan' => Plan::Business]);

    $this->actingAs($this->admin)->get(route('filament.admin.resources.expenses.index'))->assertForbidden();
});

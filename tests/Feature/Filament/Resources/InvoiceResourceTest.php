<?php

use App\Enums\InvoiceStatus;
use App\Enums\Permission;
use App\Enums\Plan;
use App\Enums\TaxMode;
use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Filament\Pages\BillingSettings;
use App\Filament\Resources\Invoices\Pages\CreateInvoice;
use App\Filament\Resources\Invoices\Pages\ListInvoices;
use App\Filament\Resources\Invoices\Pages\ViewInvoice;
use App\Filament\Resources\Invoices\RelationManagers\PaymentsRelationManager;
use App\Models\Invoice;
use App\Models\Membership;
use App\Models\ServiceAgreement;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Finance\Invoicing;
use App\Services\Platform\WorkspaceManager;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\Repeater;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

/**
 * @param  array<string, mixed>  $overrides
 */
function invoiceBillingSettings(array $overrides = []): array
{
    return [
        'legal_name' => 'FynnEdge Marketing LLP',
        'address' => 'Baner Road, Pune 411045',
        'tax_mode' => TaxMode::Gst->value,
        'tax_id' => '27aapfu0939f1zv',
        'state_code' => '27',
        'default_tax_rate' => 18,
        'default_sac_code' => '998361',
        'invoice_prefix' => 'fe',
        'payment_terms_days' => 15,
        'currency' => 'INR',
        'payment_instructions' => 'HDFC Bank, IFSC HDFC0001234',
        ...$overrides,
    ];
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 11:00', 'Asia/Kolkata'));
    $this->organization->forceFill(['settings' => ['billing' => [...invoiceBillingSettings(), 'tax_id' => '27AAPFU0939F1ZV', 'invoice_prefix' => 'FE']]])->save();
    $this->workspace = app(WorkspaceManager::class)->defaultFor($this->organization->id);
    $this->admin = User::factory()->role(UserRole::Admin)->create();
});

it('creates a draft from the form, with its GST worked out', function () {
    Repeater::fake();
    $this->actingAs($this->admin);

    Livewire::test(CreateInvoice::class)
        ->fillForm([
            'workspace_id' => $this->workspace->id,
            'currency' => 'INR',
            'place_of_supply' => '27',
            'lines' => [
                ['description' => 'Landing page design', 'sac_code' => '998361', 'quantity' => 2, 'unit_price' => 1000, 'tax_rate' => 18],
                ['description' => 'Ad creatives', 'sac_code' => '998361', 'quantity' => 1, 'unit_price' => 500, 'tax_rate' => 18],
            ],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $invoice = Invoice::query()->sole();

    expect($invoice->only(['status', 'subtotal', 'tax_total', 'total', 'created_by_user_id']))->toBe([
        'status' => InvoiceStatus::Draft, 'subtotal' => '2500.00', 'tax_total' => '450.00', 'total' => '2950.00', 'created_by_user_id' => $this->admin->id,
    ])
        ->and($invoice->lines()->pluck('position')->all())->toBe([1, 2]);

    Livewire::test(ViewInvoice::class, ['record' => $invoice->id])
        ->assertSee(['Tax invoice', 'Landing page design', 'CGST 9%', '₹2,950.00', 'FynnEdge Marketing LLP'])
        ->assertActionVisible('issue')
        ->assertActionHidden('recordPayment');
});

it('issues a draft, takes payments and shows it paid; an issued invoice cannot be edited', function () {
    $this->actingAs($this->admin);
    $invoice = Invoice::factory()->withLine(unitPrice: 2000, taxRate: 18)->create(['tax_mode' => TaxMode::Gst, 'place_of_supply' => '27']);
    app(Invoicing::class)->recalculate($invoice);

    Livewire::test(ViewInvoice::class, ['record' => $invoice->id])
        ->callAction('issue', data: ['due_in_days' => 10])
        ->assertNotified('Invoice FE/26-27/0001 issued')
        ->assertActionHidden('issue')
        ->callAction('recordPayment', data: ['amount' => 1000, 'received_on' => '2026-12-15', 'method' => 'upi', 'reference' => 'UTR9'])
        ->assertNotified('Payment recorded')
        ->callAction('recordPayment', data: ['amount' => 1360, 'received_on' => '2026-12-15', 'method' => 'bank_transfer'])
        ->assertNotified('Payment recorded: the invoice is paid')
        ->assertActionHidden('recordPayment')
        ->assertActionHidden('void');

    expect($invoice->fresh())->status->toBe(InvoiceStatus::Paid)->due_date->toDateString()->toBe('2026-12-25');

    $this->get(route('filament.admin.resources.invoices.edit', ['record' => $invoice]))->assertForbidden();

    Livewire::test(PaymentsRelationManager::class, ['ownerRecord' => $invoice->fresh(), 'pageClass' => ViewInvoice::class])
        ->assertCanSeeTableRecords($invoice->payments)
        ->callTableAction('remove', $invoice->payments()->where('reference', 'UTR9')->sole());

    expect($invoice->fresh())->status->toBe(InvoiceStatus::Issued)->amount_paid->toBe('1360.00');
});

it('shows a refusal instead of issuing while billing details are incomplete', function () {
    $this->actingAs($this->admin);
    $this->organization->forceFill(['settings' => ['billing' => [...$this->organization->settings['billing'], 'tax_id' => null]]])->save();
    $invoice = Invoice::factory()->withLine()->create(['tax_mode' => TaxMode::Gst, 'place_of_supply' => '27']);

    Livewire::test(ViewInvoice::class, ['record' => $invoice->id])
        ->callAction('issue', data: ['due_in_days' => 15])
        ->assertNotified('Not saved');

    expect($invoice->fresh()->status)->toBe(InvoiceStatus::Draft);
});

it('prepares retainer drafts from the list', function () {
    $this->actingAs($this->admin);
    ServiceAgreement::factory()->create();

    Livewire::test(ListInvoices::class)
        ->callAction('prepareRetainers', data: ['month' => '2026-12'])
        ->assertNotified('1 draft invoices prepared');

    expect(Invoice::query()->sole()->period_start->toDateString())->toBe('2026-12-01');
});

it('shows client users their own issued invoices, never drafts or payments\' details', function () {
    $theirs = Workspace::factory()->create(['name' => 'Acme Housing Finance']);
    $client = User::factory()->role(UserRole::Client, $this->organization, WorkspaceAccess::Selected)->create();
    Membership::query()->where('user_id', $client->id)->sole()->workspaces()->sync([$theirs->id]);
    $issued = app(Invoicing::class)->issue(app(Invoicing::class)->recalculate(Invoice::factory()->withLine()->create(['workspace_id' => $theirs->id, 'place_of_supply' => '27'])), 15);
    $draft = Invoice::factory()->withLine()->create(['workspace_id' => $theirs->id]);
    $otherClients = app(Invoicing::class)->issue(app(Invoicing::class)->recalculate(Invoice::factory()->withLine()->create(['place_of_supply' => '27'])), 15);
    $this->actingAs($client);
    TenantContext::restrictToWorkspaces([$theirs->id]);

    Livewire::test(ListInvoices::class)
        ->assertCanSeeTableRecords([$issued])
        ->assertCanNotSeeTableRecords([$draft, $otherClients])
        ->assertActionHidden('prepareRetainers')
        ->assertActionHidden('create');

    $this->get(route('filament.admin.resources.invoices.view', ['record' => $issued]))->assertOk()->assertSee('FE/26-27/0001');
    $this->get(route('filament.admin.resources.invoices.view', ['record' => $draft]))->assertNotFound();
    $this->get(route('filament.admin.resources.invoices.view', ['record' => $otherClients]))->assertNotFound();

    expect(PaymentsRelationManager::canViewForRecord($issued, ViewInvoice::class))->toBeFalse()
        ->and($client->can('view', $issued))->toBeTrue()
        ->and($client->can('view', $draft))->toBeFalse();
});

it('opens invoices to finance staff and client users only, on plans with finance', function () {
    foreach (array_filter(UserRole::cases(), fn (UserRole $role): bool => $role->canAccessPanel()) as $role) {
        $expected = $role->grants(Permission::ViewFinance) || $role->grants(Permission::UseClientPortal) ? 200 : 403;

        $this->actingAs(User::factory()->role($role)->create())
            ->get(route('filament.admin.resources.invoices.index'))
            ->assertStatus($expected);
    }

    $this->organization->update(['plan' => Plan::Business]);

    $this->actingAs($this->admin)->get(route('filament.admin.resources.invoices.index'))->assertForbidden();
    $this->actingAs($this->admin)->get(route('filament.admin.pages.billing-settings'))->assertForbidden();
});

it('adds a charge agreed with the client to a draft', function () {
    $agreement = ServiceAgreement::factory()->create(['workspace_id' => $this->workspace->id, 'additional_charges' => [['description' => 'Extra reel', 'amount' => '5000']]]);
    $draft = Invoice::factory()->create(['workspace_id' => $this->workspace->id]);
    $this->actingAs($this->admin);

    Livewire::test(ViewInvoice::class, ['record' => $draft->getRouteKey()])
        ->callAction('addAgreedCharge', data: ['charge' => "{$agreement->id}:0", 'quantity' => 3])
        ->assertNotified('Charge added');

    expect($draft->lines()->sole())->quantity->toBe('3.00')->unit_price->toBe('5000.00');
});

it('saves billing settings, checking the GSTIN and the state it is registered in', function () {
    $this->actingAs($this->admin);

    Livewire::test(BillingSettings::class)
        ->fillForm(invoiceBillingSettings(['tax_id' => '27AAPFU0939F1ZW']))
        ->call('save')
        ->assertHasFormErrors(['tax_id'])
        ->fillForm(invoiceBillingSettings(['state_code' => '29']))
        ->call('save')
        ->assertHasFormErrors(['state_code'])
        ->fillForm(invoiceBillingSettings(['invoice_prefix' => 'FE-1']))
        ->call('save')
        ->assertHasFormErrors(['invoice_prefix'])
        ->fillForm(invoiceBillingSettings(['overdue_reminders' => true]))
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertNotified('Billing settings saved');

    expect($this->organization->fresh()->settings['billing'])->toMatchArray([
        'tax_id' => '27AAPFU0939F1ZV',
        'state_code' => '27',
        'invoice_prefix' => 'FE',
        'tax_label' => null,
        'overdue_reminders' => true,
    ]);
});

<?php

use App\Enums\InvoiceStatus;
use App\Enums\Permission;
use App\Enums\Plan;
use App\Enums\TaxMode;
use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Filament\Pages\BillingSettings;
use App\Filament\Resources\CreditNotes\CreditNoteResource;
use App\Filament\Resources\CreditNotes\Pages\ListCreditNotes;
use App\Filament\Resources\Invoices\Pages\ViewInvoice;
use App\Filament\Resources\Invoices\RelationManagers\CreditNotesRelationManager;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\Membership;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Finance\CreditNotes;
use App\Services\Finance\Invoicing;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

/**
 * An issued GST invoice of ₹2,000 + 18% for the workspace.
 */
function invoiceToCredit(?Workspace $workspace = null): Invoice
{
    $draft = Invoice::factory()->withLine(unitPrice: 2000, taxRate: 18)->create([
        'tax_mode' => TaxMode::Gst,
        'place_of_supply' => '27',
        ...($workspace === null ? [] : ['workspace_id' => $workspace->id]),
    ]);

    return app(Invoicing::class)->issue(app(Invoicing::class)->recalculate($draft), 15);
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 11:00', 'Asia/Kolkata'));
    $this->organization->forceFill(['settings' => ['billing' => [
        'legal_name' => 'FynnEdge Marketing LLP',
        'address' => 'Baner Road, Pune 411045',
        'tax_mode' => TaxMode::Gst->value,
        'tax_id' => '27AAPFU0939F1ZV',
        'state_code' => '27',
        'default_tax_rate' => 18,
        'invoice_prefix' => 'FE',
        'payment_terms_days' => 15,
        'currency' => 'INR',
    ]]])->save();
    $this->admin = User::factory()->role(UserRole::Admin)->create();
});

it('issues a credit note from the invoice and opens it, ready to print', function () {
    $this->actingAs($this->admin);
    $invoice = invoiceToCredit();
    $line = $invoice->lines()->sole();

    Livewire::test(ViewInvoice::class, ['record' => $invoice->id])
        ->assertActionVisible('void')
        ->callAction('creditNote', data: ['reason' => 'Two posts were not published', 'amounts' => [$line->id => 500]])
        ->assertHasNoActionErrors()
        ->assertNotified('Credit note CN/26-27/0001 issued')
        ->assertRedirect(CreditNoteResource::getUrl('view', ['record' => CreditNote::query()->sole()]));

    expect($invoice->fresh())->amount_credited->toBe('590.00')->status->toBe(InvoiceStatus::Issued);

    Livewire::test(ViewInvoice::class, ['record' => $invoice->id])->assertActionHidden('void');

    $this->get(route('filament.admin.resources.credit-notes.view', ['record' => CreditNote::query()->sole()]))
        ->assertOk()
        ->assertSee(['Credit note', 'CN/26-27/0001', 'Against invoice', 'FE/26-27/0001', 'Two posts were not published', 'CGST 9%'])
        ->assertDontSee('Bill to');

    $this->get(route('filament.admin.resources.invoices.view', ['record' => $invoice]))
        ->assertSee(['Credited', '₹590.00', 'Balance due', '₹1,770.00']);
});

it('offers credit notes only on issued invoices with something left to take back', function () {
    $this->actingAs($this->admin);
    $draft = Invoice::factory()->withLine()->create();
    $invoice = invoiceToCredit();

    Livewire::test(ViewInvoice::class, ['record' => $draft->id])->assertActionHidden('creditNote');

    app(CreditNotes::class)->issue($invoice, [$invoice->lines()->sole()->id => '2000'], 'Cancelled');

    Livewire::test(ViewInvoice::class, ['record' => $invoice->id])->assertActionHidden('creditNote');
    expect($invoice->fresh()->status)->toBe(InvoiceStatus::Paid);
});

it('shows a refusal when the credit note cannot be issued', function () {
    $this->actingAs($this->admin);
    $invoice = invoiceToCredit();
    $this->organization->forceFill(['settings' => ['billing' => [...$this->organization->settings['billing'], 'credit_note_prefix' => 'FE']]])->save();

    Livewire::test(ViewInvoice::class, ['record' => $invoice->id])
        ->callAction('creditNote', data: ['reason' => 'Discount', 'amounts' => [$invoice->lines()->sole()->id => 100]])
        ->assertNotified('Not saved');

    expect(CreditNote::query()->count())->toBe(0);
});

it('keeps the issuing to finance managers', function () {
    $invoice = invoiceToCredit();
    $this->actingAs(User::factory()->role(UserRole::Analyst)->create());

    Livewire::test(ViewInvoice::class, ['record' => $invoice->id])
        ->assertOk()
        ->assertActionHidden('creditNote');
});

it('shows client users the credit notes of their own clients only', function () {
    $theirs = Workspace::factory()->create(['name' => 'Acme Housing Finance']);
    $client = User::factory()->role(UserRole::Client, $this->organization, WorkspaceAccess::Selected)->create();
    Membership::query()->where('user_id', $client->id)->sole()->workspaces()->sync([$theirs->id]);
    $theirInvoice = invoiceToCredit($theirs);
    $theirNote = app(CreditNotes::class)->issue($theirInvoice, [$theirInvoice->lines()->sole()->id => '100'], 'Discount');
    $otherInvoice = invoiceToCredit();
    $otherNote = app(CreditNotes::class)->issue($otherInvoice, [$otherInvoice->lines()->sole()->id => '100'], 'Discount');
    $this->actingAs($client);
    TenantContext::restrictToWorkspaces([$theirs->id]);

    Livewire::test(ListCreditNotes::class)
        ->assertCanSeeTableRecords([$theirNote])
        ->assertCanNotSeeTableRecords([$otherNote]);

    $this->get(route('filament.admin.resources.credit-notes.view', ['record' => $theirNote]))->assertOk()->assertSee($theirNote->number);
    $this->get(route('filament.admin.resources.credit-notes.view', ['record' => $otherNote]))->assertNotFound();

    expect(CreditNotesRelationManager::canViewForRecord($theirInvoice, ViewInvoice::class))->toBeTrue();

    Livewire::test(ViewInvoice::class, ['record' => $theirInvoice->id])->assertActionHidden('creditNote');
});

it('opens credit notes to finance staff and client users only, on plans with finance', function () {
    foreach (array_filter(UserRole::cases(), fn (UserRole $role): bool => $role->canAccessPanel()) as $role) {
        $expected = $role->grants(Permission::ViewFinance) || $role->grants(Permission::UseClientPortal) ? 200 : 403;

        $this->actingAs(User::factory()->role($role)->create())
            ->get(route('filament.admin.resources.credit-notes.index'))
            ->assertStatus($expected);
    }

    $this->organization->update(['plan' => Plan::Business]);

    $this->actingAs($this->admin)->get(route('filament.admin.resources.credit-notes.index'))->assertForbidden();
});

it('saves a credit note prefix of its own', function () {
    $this->actingAs($this->admin);

    Livewire::test(BillingSettings::class)
        ->assertFormSet(['credit_note_prefix' => 'CN'])
        ->fillForm(['credit_note_prefix' => 'fe'])
        ->call('save')
        ->assertHasFormErrors(['credit_note_prefix'])
        ->fillForm(['credit_note_prefix' => 'fecn'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->organization->fresh()->settings['billing']['credit_note_prefix'])->toBe('FECN');
});

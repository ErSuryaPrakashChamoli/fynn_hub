<?php

use App\Enums\InvoiceStatus;
use App\Enums\TaxMode;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Project;
use App\Models\ServiceAgreement;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Content\Scanning\ScanResult;
use App\Services\Finance\ExpenseLedger;
use App\Services\Finance\Invoicing;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 11:00', 'Asia/Kolkata'));
    $this->organization->forceFill(['settings' => [...$this->organization->settings ?? [], 'billing' => [
        'legal_name' => 'FynnEdge Marketing LLP', 'address' => 'Pune', 'tax_mode' => TaxMode::Gst->value, 'tax_id' => '27AAPFU0939F1ZV',
        'state_code' => '27', 'default_tax_rate' => 18, 'default_sac_code' => '998361',
    ]]])->save();
    $this->client = Workspace::factory()->create();
    $this->draft = Invoice::factory()->create(['workspace_id' => $this->client->id, 'tax_mode' => TaxMode::Gst, 'place_of_supply' => '27']);
    $this->ledger = app(ExpenseLedger::class);
    $this->finance = User::factory()->role(UserRole::Admin)->create();
});

it('charges billable expenses on at what they cost less the tax claimed back, one line each', function () {
    $shoot = Expense::factory()->billableTo($this->client->id)->create(['description' => 'Product shoot', 'vendor' => 'Studio Nine', 'spent_on' => '2026-12-10', 'amount' => 11800, 'tax_amount' => 1800]);
    $prints = Expense::factory()->billableTo($this->client->id)->create(['description' => 'Flyer printing', 'vendor' => null, 'spent_on' => '2026-12-02', 'amount' => 3000]);

    expect($this->ledger->addToInvoice($this->draft, [$shoot->id, (string) $prints->id, $shoot->id], $this->finance))->toBe(2);

    $invoice = $this->draft->fresh();
    expect($invoice->lines->map->only(['position', 'description', 'unit_price', 'tax_rate', 'sac_code'])->all())->toBe([
        ['position' => 1, 'description' => 'Flyer printing, 02 Dec 2026', 'unit_price' => '3000.00', 'tax_rate' => '18.00', 'sac_code' => '998361'],
        ['position' => 2, 'description' => 'Product shoot (Studio Nine), 10 Dec 2026', 'unit_price' => '10000.00', 'tax_rate' => '18.00', 'sac_code' => '998361'],
    ])
        ->and($invoice)->subtotal->toBe('13000.00')->tax_total->toBe('2340.00')
        ->and($shoot->fresh()->invoice_line_id)->toBe($invoice->lines[1]->id)
        ->and($this->ledger->billableFor($invoice))->toBeEmpty()
        ->and(AuditLog::query()->where('action', 'invoice.expenses_added')->sole()->properties)->toBe(['expenses' => [$prints->id, $shoot->id]]);
});

it('only offers and adds the client\'s unbilled billable expenses in the invoice\'s currency', function (Closure $expense) {
    $offered = Expense::factory()->billableTo($this->client->id)->create();
    $unsuitable = $expense($this->client);

    expect($this->ledger->billableFor($this->draft)->modelKeys())->toBe([$offered->id])
        ->and(fn () => $this->ledger->addToInvoice($this->draft, [$offered->id, $unsuitable->id]))->toThrow(ValidationException::class, 'Choose billable expenses of this client')
        ->and($offered->fresh()->invoice_line_id)->toBeNull()
        ->and($this->draft->lines()->count())->toBe(0);
})->with([
    'not billable' => [fn (Workspace $client) => Expense::factory()->create(['workspace_id' => $client->id])],
    'another client\'s' => [fn () => Expense::factory()->billableTo(Workspace::factory()->create()->id)->create()],
    'in dollars' => [fn (Workspace $client) => Expense::factory()->billableTo($client->id)->create(['currency' => 'USD'])],
    'already on an invoice' => [function (Workspace $client) {
        $expense = Expense::factory()->billableTo($client->id)->create();
        app(ExpenseLedger::class)->addToInvoice(Invoice::factory()->create(['workspace_id' => $client->id]), [$expense->id]);

        return $expense;
    }],
]);

it('records an expense for one of the client\'s services or projects only', function () {
    $client = Workspace::factory()->create();
    $elsewhere = Workspace::factory()->create();
    $agreement = ServiceAgreement::factory()->create(['workspace_id' => $client->id]);
    $project = Project::factory()->create(['workspace_id' => $client->id]);

    $expense = Expense::factory()->billableTo($client->id)->create(['service_agreement_id' => $agreement->id, 'project_id' => $project->id]);

    expect($expense->fresh())->service_agreement_id->toBe($agreement->id)->project_id->toBe($project->id)
        ->and(fn () => Expense::factory()->billableTo($elsewhere->id)->create(['service_agreement_id' => $agreement->id]))->toThrow(ValidationException::class, 'this client\'s service agreements')
        ->and(fn () => Expense::factory()->billableTo($elsewhere->id)->create(['project_id' => $project->id]))->toThrow(ValidationException::class, 'this client\'s projects')
        ->and(Expense::factory()->create(['service_agreement_id' => $agreement->id, 'project_id' => $project->id]))->service_agreement_id->toBeNull()->project_id->toBeNull();
});

it('adds expense lines after the lines a draft already has', function () {
    $this->draft->lines()->create(['position' => 1, 'description' => 'Social media management', 'quantity' => 1, 'unit_price' => 40000, 'tax_rate' => 18]);
    $expense = Expense::factory()->billableTo($this->client->id)->create(['description' => 'Product shoot']);

    $this->ledger->addToInvoice($this->draft, [$expense->id]);

    expect($this->draft->lines()->pluck('description', 'position')->all())->toBe([1 => 'Social media management', 2 => 'Product shoot (Canva), 15 Dec 2026']);
});

it('adds expenses to drafts only', function () {
    $expense = Expense::factory()->billableTo($this->client->id)->create();
    $issued = app(Invoicing::class)->issue(app(Invoicing::class)->recalculate(Invoice::factory()->withLine()->create(['workspace_id' => $this->client->id, 'place_of_supply' => '27'])), 15);

    expect(fn () => $this->ledger->addToInvoice($issued, [$expense->id]))->toThrow(ValidationException::class, 'only be added to a draft')
        ->and(fn () => $this->ledger->addToInvoice($this->draft, []))->toThrow(ValidationException::class, 'at least one expense');
});

it('frees an expense when its line leaves the draft, the draft is deleted, or the invoice is voided', function () {
    $expense = Expense::factory()->billableTo($this->client->id)->create();
    $this->ledger->addToInvoice($this->draft, [$expense->id]);

    $this->draft->lines()->sole()->delete();
    expect($expense->fresh()->isBilled())->toBeFalse();

    $this->ledger->addToInvoice($this->draft, [$expense->id]);
    $this->draft->delete();
    expect($expense->fresh()->isBilled())->toBeFalse();

    $draft = Invoice::factory()->create(['workspace_id' => $this->client->id, 'place_of_supply' => '27']);
    $this->ledger->addToInvoice($draft, [$expense->id]);
    $issued = app(Invoicing::class)->issue($draft, 15);
    expect($expense->fresh()->isBilled())->toBeTrue();

    app(Invoicing::class)->void($issued, 'Billed to the wrong entity');
    expect($expense->fresh()->isBilled())->toBeFalse()
        ->and($issued->fresh()->status)->toBe(InvoiceStatus::Void);
});

it('keeps a billed expense as it was billed', function () {
    $expense = Expense::factory()->billableTo($this->client->id)->create();
    $this->ledger->addToInvoice($this->draft, [$expense->id]);

    expect($this->finance->can('update', $expense->fresh()))->toBeFalse()
        ->and($this->finance->can('delete', $expense->fresh()))->toBeFalse()
        ->and($this->finance->can('update', Expense::factory()->create()))->toBeTrue();
});

it('serves a receipt through an audited download, and deletes it with its expense or when replaced', function () {
    Storage::fake('local');
    scansAs(ScanResult::clean());
    Storage::disk('local')->put('expense-receipts/1/shoot.pdf', '%PDF-1.4 receipt');
    Storage::disk('local')->put('expense-receipts/1/shoot-corrected.pdf', '%PDF-1.4 corrected');
    $expense = Expense::factory()->create(['receipt_path' => 'expense-receipts/1/shoot.pdf', 'receipt_name' => 'Studio Nine invoice.pdf'])->refresh();

    expect($expense->receipt_disk)->toBe('local');

    $response = $this->ledger->downloadReceipt($expense, $this->finance);
    expect($response->headers->get('content-disposition'))->toContain('Studio Nine invoice.pdf')
        ->and(AuditLog::query()->where('action', 'expense.receipt_downloaded')->sole()->user_id)->toBe($this->finance->id);

    $expense->update(['receipt_path' => 'expense-receipts/1/shoot-corrected.pdf', 'receipt_name' => 'corrected.pdf']);
    Storage::disk('local')->assertMissing('expense-receipts/1/shoot.pdf');

    $expense->delete();
    Storage::disk('local')->assertMissing('expense-receipts/1/shoot-corrected.pdf');
});

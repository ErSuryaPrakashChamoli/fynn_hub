<?php

use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Enums\TaxMode;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\User;
use App\Services\Finance\CreditNoteDocument;
use App\Services\Finance\CreditNotes;
use App\Services\Finance\InvoiceDocument;
use App\Services\Finance\Invoicing;
use App\Services\Platform\WorkspaceManager;
use App\Services\Reports\ProfitabilityReport;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

/**
 * GST billing from Maharashtra: invoices FE/…, credit notes CN/… unless set.
 *
 * @param  array<string, mixed>  $overrides
 */
function creditNoteBilling(array $overrides = []): void
{
    test()->organization->forceFill(['settings' => [...test()->organization->settings ?? [], 'billing' => [
        'legal_name' => 'FynnEdge Marketing LLP',
        'address' => 'Baner Road, Pune 411045',
        'tax_mode' => TaxMode::Gst->value,
        'tax_id' => '27AAPFU0939F1ZV',
        'state_code' => '27',
        'default_tax_rate' => 18,
        'invoice_prefix' => 'FE',
        'currency' => 'INR',
        ...$overrides,
    ]]])->save();
}

/**
 * An issued GST invoice with a line per price, each taxed at 18%.
 *
 * @param  list<float>  $prices
 */
function issuedForCredit(array $prices = [40000, 10000], string $placeOfSupply = '27'): Invoice
{
    $invoice = Invoice::factory()->create([
        'workspace_id' => app(WorkspaceManager::class)->defaultFor(test()->organization->id)->id,
        'tax_mode' => TaxMode::Gst,
        'place_of_supply' => $placeOfSupply,
    ]);

    foreach ($prices as $index => $price) {
        $invoice->lines()->create(['position' => $index + 1, 'description' => 'Service '.($index + 1), 'quantity' => 1, 'unit_price' => $price, 'tax_rate' => 18]);
    }

    return app(Invoicing::class)->issue(app(Invoicing::class)->recalculate($invoice), 15);
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 11:00', 'Asia/Kolkata'));
    creditNoteBilling();
    $this->creditNotes = app(CreditNotes::class);
    $this->finance = User::factory()->role(UserRole::Admin)->create();
});

it('takes back part of a line with CGST and SGST, in its own number series, and lowers the balance', function () {
    $invoice = issuedForCredit();
    $line = $invoice->lines->first();

    $note = $this->creditNotes->issue($invoice, [$line->id => '5000'], 'Discount agreed for a late campaign', $this->finance);

    expect($note->only(['number', 'subtotal', 'tax_total', 'total', 'reason', 'place_of_supply']))->toBe([
        'number' => 'CN/26-27/0001',
        'subtotal' => '5000.00',
        'tax_total' => '900.00',
        'total' => '5900.00',
        'reason' => 'Discount agreed for a late campaign',
        'place_of_supply' => '27',
    ])
        ->and($note->tax_breakdown)->toBe([
            ['label' => 'CGST', 'rate' => 9, 'amount' => '450.00'],
            ['label' => 'SGST', 'rate' => 9, 'amount' => '450.00'],
        ])
        ->and($note->lines->sole()->only(['invoice_line_id', 'description', 'amount', 'tax_amount']))->toBe([
            'invoice_line_id' => $line->id,
            'description' => 'Service 1',
            'amount' => '5000.00',
            'tax_amount' => '900.00',
        ])
        ->and($note->seller['tax_id'])->toBe('27AAPFU0939F1ZV')
        ->and($invoice->refresh()->only(['amount_credited', 'status']))->toBe(['amount_credited' => '5900.00', 'status' => InvoiceStatus::Issued])
        ->and($invoice->balance())->toBe(53100.0)
        ->and($this->creditNotes->creditable($invoice))->toBe([$line->id => 3_500_000, $invoice->lines->last()->id => 1_000_000])
        ->and(AuditLog::query()->where('action', 'credit_note.issued')->sole()->user_id)->toBe($this->finance->id);

    expect(app(Invoicing::class)->issue(tap(Invoice::factory()->create(['tax_mode' => TaxMode::Gst, 'place_of_supply' => '27']), fn (Invoice $draft) => $draft->lines()->create(['position' => 1, 'description' => 'Ads', 'quantity' => 1, 'unit_price' => 100, 'tax_rate' => 18])), 15)->number)
        ->toBe('FE/26-27/0002')
        ->and($this->creditNotes->issue($invoice, [$line->id => '1000'], 'Second discount')->number)->toBe('CN/26-27/0002');
});

it('charges IGST back to a client in another state', function () {
    $invoice = issuedForCredit([20000], '29');

    $note = $this->creditNotes->issue($invoice, [$invoice->lines->sole()->id => '20000'], 'Campaign cancelled');

    expect($note->tax_breakdown)->toBe([['label' => 'IGST', 'rate' => 18, 'amount' => '3600.00']])
        ->and($note->total)->toBe('23600.00');
});

it('settles an unpaid invoice it fully takes back, and refuses to take back more', function () {
    $invoice = issuedForCredit([40000]);
    $line = $invoice->lines->sole();

    $this->creditNotes->issue($invoice, [$line->id => '40000'], 'Work not delivered');

    expect($invoice->refresh()->status)->toBe(InvoiceStatus::Paid)
        ->and($invoice->balanceMinor())->toBe(0)
        ->and(fn () => $this->creditNotes->issue($invoice, [$line->id => '1'], 'Again'))->toThrow(ValidationException::class, 'No more than INR 0.00 can still be credited on "Service 1".')
        ->and(fn () => app(Invoicing::class)->void($invoice, 'Mistake'))->toThrow(ValidationException::class);
});

it('leaves a refund due when a paid invoice is credited', function () {
    $invoice = issuedForCredit([10000]);
    app(Invoicing::class)->recordPayment($invoice, '11800', CarbonImmutable::today('Asia/Kolkata'), PaymentMethod::BankTransfer);

    $this->creditNotes->issue($invoice, [$invoice->lines->sole()->id => '2000'], 'Rate corrected');
    $document = app(InvoiceDocument::class)->data($invoice->refresh());

    expect($invoice->status)->toBe(InvoiceStatus::Paid)
        ->and($invoice->balanceMinor())->toBe(-236_000)
        ->and($document['credited'])->toBe('₹2,360.00')
        ->and($document['balance_label'])->toBe('Refund due')
        ->and($document['balance'])->toBe('₹2,360.00');
});

it('settles an invoice when a payment covers what credit notes left to pay', function () {
    $invoice = issuedForCredit([10000]);
    $this->creditNotes->issue($invoice, [$invoice->lines->sole()->id => '2000'], 'Part of the work was dropped');

    app(Invoicing::class)->recordPayment($invoice, '9440', CarbonImmutable::today('Asia/Kolkata'), PaymentMethod::BankTransfer);

    expect($invoice->refresh()->status)->toBe(InvoiceStatus::Paid)
        ->and($invoice->balanceMinor())->toBe(0);
});

it('keeps an invoice settled when a payment is removed but credit notes cover the rest', function () {
    $invoice = issuedForCredit([10000]);
    $payment = app(Invoicing::class)->recordPayment($invoice, '5900', CarbonImmutable::today('Asia/Kolkata'), PaymentMethod::Upi);
    $this->creditNotes->issue($invoice, [$invoice->lines->sole()->id => '5000'], 'Half the work was dropped');

    expect($invoice->refresh()->status)->toBe(InvoiceStatus::Paid);

    app(Invoicing::class)->removePayment($payment);

    expect($invoice->refresh()->status)->toBe(InvoiceStatus::Issued)
        ->and($invoice->balance())->toBe(5900.0);
});

it('refuses what a credit note cannot be', function (Closure $arrange, string $message) {
    $invoice = issuedForCredit([10000]);
    [$target, $amounts, $reason] = $arrange($invoice);

    expect(fn () => $this->creditNotes->issue($target, $amounts, $reason))->toThrow(ValidationException::class, $message)
        ->and(CreditNote::query()->count())->toBe(0)
        ->and($invoice->refresh()->amount_credited)->toBe('0.00');
})->with([
    'no reason' => [fn (Invoice $invoice) => [$invoice, [$invoice->lines->sole()->id => '100'], '  '], 'Give the reason for the credit note.'],
    'no amount' => [fn (Invoice $invoice) => [$invoice, [$invoice->lines->sole()->id => '0'], 'Discount'], 'Enter an amount to credit on at least one line.'],
    'a negative amount' => [fn (Invoice $invoice) => [$invoice, [$invoice->lines->sole()->id => '-5'], 'Discount'], 'Amounts cannot be below zero.'],
    'more than the line' => [fn (Invoice $invoice) => [$invoice, [$invoice->lines->sole()->id => '10000.01'], 'Discount'], 'No more than INR 10000.00 can still be credited'],
    'another invoice\'s line' => [fn (Invoice $invoice) => [$invoice, [issuedForCredit([500])->lines->sole()->id => '100'], 'Discount'], 'A line does not belong to this invoice.'],
    'a voided invoice' => [fn (Invoice $invoice) => [app(Invoicing::class)->void($invoice, 'Raised twice'), [$invoice->lines->sole()->id => '100'], 'Discount'], 'Credit notes are issued only against an issued invoice.'],
    'the invoice prefix' => [function (Invoice $invoice) {
        creditNoteBilling(['credit_note_prefix' => 'FE']);

        return [$invoice->fresh(), [$invoice->lines->sole()->id => '100'], 'Discount'];
    }, 'Choose a credit note prefix different from the invoice prefix'],
]);

it('refuses a draft with an amount on one of its lines', function () {
    $draft = Invoice::factory()->withLine()->create();

    expect(fn () => $this->creditNotes->issue($draft, [$draft->lines()->sole()->id => '100'], 'Discount'))
        ->toThrow(ValidationException::class, 'Credit notes are issued only against an issued invoice.');
});

it('allows GST credit notes until 30 November after the invoice\'s financial year', function () {
    $invoice = issuedForCredit([10000]);
    $line = $invoice->lines->sole();

    expect($this->creditNotes->deadline($invoice)->toDateString())->toBe('2027-11-30');

    $this->travelTo(CarbonImmutable::parse('2027-11-30 22:00', 'Asia/Kolkata'));
    expect($this->creditNotes->issue($invoice, [$line->id => '100'], 'Late discount')->number)->toBe('CN/27-28/0001');

    $this->travelTo(CarbonImmutable::parse('2027-12-01 09:00', 'Asia/Kolkata'));
    expect(fn () => $this->creditNotes->issue($invoice, [$line->id => '100'], 'Too late'))
        ->toThrow(ValidationException::class, 'Under GST, a credit note for this invoice had to be issued by 30 Nov 2027.');
});

it('counts the deadline day in the organisation\'s own calendar, wherever it is', function () {
    $this->organization->update(['timezone' => 'America/New_York']);
    $invoice = issuedForCredit([10000]);

    $this->travelTo(CarbonImmutable::parse('2027-11-30 23:00', 'America/New_York'));

    expect($this->creditNotes->issue($invoice, [$invoice->lines->sole()->id => '100'], 'Late discount')->issue_date->toDateString())->toBe('2027-11-30');
});

it('sets no deadline outside GST', function () {
    creditNoteBilling(['tax_mode' => TaxMode::None->value, 'tax_id' => null, 'state_code' => null]);
    $invoice = Invoice::factory()->withLine(unitPrice: 1000)->create();
    $invoice = app(Invoicing::class)->issue($invoice, 15);

    expect($this->creditNotes->deadline($invoice))->toBeNull()
        ->and($this->creditNotes->issue($invoice, [$invoice->lines()->sole()->id => '1000'], 'Cancelled')->number)->toBe('CN/2026/0001');
});

it('prints the invoice it reduces, the reason and the parties, without payment instructions', function () {
    creditNoteBilling(['payment_instructions' => 'HDFC Bank, A/c 50200012345678']);
    $invoice = issuedForCredit([10000]);
    $note = $this->creditNotes->issue($invoice, [$invoice->lines->sole()->id => '1000'], 'Rate corrected');

    $document = app(CreditNoteDocument::class)->data($note);

    expect($document)->toMatchArray([
        'title' => 'Credit note',
        'number' => 'CN/26-27/0001',
        'references' => ['Against invoice' => $invoice->number.' of 15 Dec 2026', 'Reason' => 'Rate corrected'],
        'buyer_label' => 'Issued to',
        'show_quantity' => false,
        'total' => '₹1,180.00',
    ])
        ->and($document['seller']['payment_instructions'])->toBeNull()
        ->and($document['seller']['name'])->toBe('FynnEdge Marketing LLP');
});

it('takes credit notes off the month\'s revenue', function () {
    $invoice = issuedForCredit([40000]);
    $this->creditNotes->issue($invoice, [$invoice->lines->sole()->id => '10000'], 'Discount');

    $row = app(ProfitabilityReport::class)->forMonth(CarbonImmutable::parse('2026-12-01', 'Asia/Kolkata'))['rows']
        ->firstWhere('workspace_id', $invoice->workspace_id);

    expect($row['revenue'])->toBe(30000.0);
});

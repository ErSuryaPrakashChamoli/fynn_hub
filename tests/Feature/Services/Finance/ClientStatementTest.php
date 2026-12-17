<?php

use App\Enums\InvoiceStatus;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\Workspace;
use App\Services\Finance\ClientStatement;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->workspace = Workspace::factory()->create();
    $this->statements = app(ClientStatement::class);
});

/**
 * An issued invoice of the test client for the given total, without tax.
 *
 * @param  array<string, mixed>  $attributes
 */
function statementInvoice(string $number, string $issued, string $due, float $total, array $attributes = []): Invoice
{
    return Invoice::factory()->create([
        'workspace_id' => test()->workspace->id,
        'status' => InvoiceStatus::Issued,
        'number' => $number,
        'issue_date' => $issued,
        'due_date' => $due,
        'subtotal' => $total,
        'tax_total' => 0,
        'total' => $total,
        ...$attributes,
    ]);
}

function statementPayment(Invoice $invoice, float $amount, string $receivedOn): void
{
    InvoicePayment::factory()->create(['invoice_id' => $invoice->id, 'amount' => $amount, 'received_on' => $receivedOn]);
}

function statementCredit(Invoice $invoice, float $amount, string $issuedOn, string $number = 'CN/0001'): void
{
    CreditNote::factory()->create(['invoice_id' => $invoice->id, 'number' => $number, 'issue_date' => $issuedOn, 'subtotal' => $amount, 'total' => $amount]);
}

it('brings the balance forward and lists the period\'s invoices, payments and credit notes with a running balance', function () {
    $october = statementInvoice('FE/0001', '2026-10-05', '2026-10-20', 10000);
    statementPayment($october, 6000, '2026-10-25');
    $november = statementInvoice('FE/0002', '2026-11-03', '2026-11-18', 20000);
    statementPayment($october, 4000, '2026-11-10');
    statementCredit($november, 2000, '2026-11-20');
    statementInvoice('FE/0003', '2026-12-01', '2026-12-16', 5000);
    statementInvoice('FE/0004', '2026-11-05', '2026-11-20', 7000, ['status' => InvoiceStatus::Void]);
    Invoice::factory()->create(['workspace_id' => $this->workspace->id, 'total' => 9000]);
    statementInvoice('FE/0005', '2026-11-06', '2026-11-21', 300, ['currency' => 'USD']);
    statementInvoice('FE/0006', '2026-11-07', '2026-11-22', 800, ['workspace_id' => Workspace::factory()->create()->id]);

    $statement = $this->statements->for($this->workspace, CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2026-11-30'), 'INR');

    expect($statement['opening'])->toBe(4000.0)
        ->and(array_map(fn (array $entry): array => [$entry['date']->toDateString(), $entry['kind'], $entry['reference'], $entry['debit'], $entry['credit'], $entry['balance']], $statement['entries']))->toBe([
            ['2026-11-03', 'Invoice', 'FE/0002', 20000.0, 0.0, 24000.0],
            ['2026-11-10', 'Payment', 'FE/0001', 0.0, 4000.0, 20000.0],
            ['2026-11-20', 'Credit note', 'CN/0001', 0.0, 2000.0, 18000.0],
        ])
        ->and($statement['closing'])->toBe(18000.0)
        ->and($statement['outstanding'])->toHaveCount(1)
        ->and($statement['outstanding'][0])->number->toBe('FE/0002')->days_overdue->toBe(12)->balance->toBe(18000.0)
        ->and(array_sum($statement['ageing']))->toBe($statement['closing']);
});

it('ages what is owed by days past due, and counts an over-credited invoice as credit', function () {
    statementInvoice('FE/0001', '2026-12-20', '2027-01-10', 1000);
    statementInvoice('FE/0002', '2026-12-01', '2026-12-20', 2000);
    statementInvoice('FE/0003', '2026-11-01', '2026-11-15', 3000);
    statementInvoice('FE/0004', '2026-10-01', '2026-10-15', 4000);
    statementInvoice('FE/0005', '2026-07-15', '2026-08-01', 5000);
    $overCredited = statementInvoice('FE/0006', '2026-12-01', '2026-12-16', 1000, ['status' => InvoiceStatus::Paid]);
    statementPayment($overCredited, 1000, '2026-12-10');
    statementCredit($overCredited, 500, '2026-12-12');

    $statement = $this->statements->for($this->workspace, CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-12-31'), 'INR');

    expect($statement['ageing'])->toBe([
        'not_due' => 1000.0,
        'days_1_30' => 2000.0,
        'days_31_60' => 3000.0,
        'days_61_90' => 4000.0,
        'over_90' => 5000.0,
        'credit' => -500.0,
    ])
        ->and($statement['closing'])->toBe(14500.0)
        ->and(array_column($statement['outstanding'], 'bucket'))->toBe(['over_90', 'days_61_90', 'days_31_60', 'days_1_30', 'not_due']);
});

<?php

namespace App\Services\Finance;

use App\Enums\InvoiceStatus;
use App\Enums\TaxMode;
use App\Models\Invoice;
use App\Support\Finance\GstStates;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Number;

/**
 * What an invoice shows, on screen, on paper and in email: the parties as
 * kept at issue (for a draft, as they are now), the lines, the tax
 * breakdown and the totals, formatted in the invoice's currency.
 */
class InvoiceDocument
{
    /**
     * @return array{title: string, number: string, status: InvoiceStatus, issue_date: ?string, due_date: ?string, period: ?string, place_of_supply: ?string, seller: array<string, mixed>, buyer: array<string, mixed>, lines: list<array{description: string, sac_code: ?string, quantity: string, unit_price: string, tax_rate: ?string, amount: string}>, breakdown: list<array{label: string, amount: string}>, subtotal: string, total: string, paid: ?string, credited: ?string, balance: ?string, balance_label: string, notes: ?string, show_tax: bool, show_sac: bool}
     */
    public function data(Invoice $invoice): array
    {
        $invoice->loadMissing(['lines', 'workspace', 'organization']);
        $profile = BillingProfile::for($invoice->organization ?? TenantContext::organization());
        $money = fn (mixed $amount): string => Number::currency((float) $amount, $invoice->currency, 'en_IN');
        $showTax = $invoice->tax_mode !== TaxMode::None;
        $seller = $invoice->seller ?? [...$profile->snapshot(), 'tax_label' => $profile->taxLabel];
        $buyer = $invoice->buyer ?? [
            'name' => $invoice->workspace?->legal_name ?: $invoice->workspace?->name,
            'address' => $invoice->workspace?->billing_address,
            'tax_id' => $invoice->workspace?->tax_id,
            'state_code' => $invoice->place_of_supply,
            'state' => GstStates::name($invoice->place_of_supply),
        ];
        $settled = in_array($invoice->status, [InvoiceStatus::Issued, InvoiceStatus::Paid], true);

        return [
            'title' => $invoice->tax_mode === TaxMode::Gst ? 'Tax invoice' : 'Invoice',
            'number' => $invoice->number ?? 'Draft',
            'status' => $invoice->status,
            'issue_date' => $invoice->issue_date?->format('d M Y'),
            'due_date' => $invoice->due_date?->format('d M Y'),
            'period' => $invoice->period_start?->format('F Y'),
            'place_of_supply' => $invoice->tax_mode === TaxMode::Gst && $invoice->place_of_supply !== null
                ? $invoice->place_of_supply.' – '.GstStates::name($invoice->place_of_supply)
                : null,
            'seller' => $seller,
            'buyer' => $buyer,
            'lines' => $invoice->lines->map(fn ($line): array => [
                'description' => $line->description,
                'sac_code' => $line->sac_code,
                'quantity' => rtrim(rtrim((string) $line->quantity, '0'), '.'),
                'unit_price' => $money($line->unit_price),
                'tax_rate' => $showTax ? rtrim(rtrim((string) $line->tax_rate, '0'), '.').'%' : null,
                'amount' => $money($line->amount),
            ])->values()->all(),
            'breakdown' => array_map(fn (array $row): array => [
                'label' => $row['label'].' '.rtrim(rtrim(number_format((float) $row['rate'], 2, '.', ''), '0'), '.').'%',
                'amount' => $money($row['amount']),
            ], $invoice->tax_breakdown ?? []),
            'subtotal' => $money($invoice->subtotal),
            'total' => $money($invoice->total),
            'paid' => $settled && Invoice::toMinor($invoice->amount_paid) > 0 ? $money($invoice->amount_paid) : null,
            'credited' => $settled && Invoice::toMinor($invoice->amount_credited) > 0 ? $money($invoice->amount_credited) : null,
            'balance' => $settled ? $money(abs($invoice->balance())) : null,
            'balance_label' => $invoice->balanceMinor() < 0 ? 'Refund due' : 'Balance due',
            'notes' => $invoice->notes,
            'show_tax' => $showTax,
            'show_sac' => $invoice->lines->contains(fn ($line): bool => filled($line->sac_code)),
        ];
    }
}

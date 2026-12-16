<?php

namespace App\Services\Finance;

use App\Enums\TaxMode;
use App\Models\CreditNote;
use App\Models\CreditNoteLine;
use App\Support\Finance\GstStates;
use Illuminate\Support\Number;

/**
 * What a credit note shows, on screen and on paper, in the layout of an
 * invoice: the invoice it reduces and why, the parties as on that
 * invoice, the taxable value and tax taken back per line, and the total.
 */
class CreditNoteDocument
{
    /**
     * @return array<string, mixed> the keys of InvoiceDocument::data(), plus references, buyer_label and show_quantity
     */
    public function data(CreditNote $creditNote): array
    {
        $creditNote->loadMissing(['lines', 'invoice']);
        $money = fn (mixed $amount): string => Number::currency((float) $amount, $creditNote->currency, 'en_IN');
        $showTax = $creditNote->tax_mode !== TaxMode::None;
        $invoice = $creditNote->invoice;

        return [
            'title' => 'Credit note',
            'number' => $creditNote->number,
            'status' => null,
            'issue_date' => $creditNote->issue_date->format('d M Y'),
            'due_date' => null,
            'period' => null,
            'place_of_supply' => $creditNote->tax_mode === TaxMode::Gst && $creditNote->place_of_supply !== null
                ? $creditNote->place_of_supply.' – '.GstStates::name($creditNote->place_of_supply)
                : null,
            'references' => [
                'Against invoice' => trim(($invoice?->number ?? '').' of '.($invoice?->issue_date?->format('d M Y') ?? '')),
                'Reason' => $creditNote->reason,
            ],
            'seller' => [...($creditNote->seller ?? []), 'payment_instructions' => null],
            'buyer' => $creditNote->buyer ?? [],
            'buyer_label' => 'Issued to',
            'show_quantity' => false,
            'lines' => $creditNote->lines->map(fn (CreditNoteLine $line): array => [
                'description' => $line->description,
                'sac_code' => $line->sac_code,
                'quantity' => null,
                'unit_price' => null,
                'tax_rate' => $showTax ? rtrim(rtrim((string) $line->tax_rate, '0'), '.').'%' : null,
                'amount' => $money($line->amount),
            ])->values()->all(),
            'breakdown' => array_map(fn (array $row): array => [
                'label' => $row['label'].' '.rtrim(rtrim(number_format((float) $row['rate'], 2, '.', ''), '0'), '.').'%',
                'amount' => $money($row['amount']),
            ], $creditNote->tax_breakdown ?? []),
            'subtotal' => $money($creditNote->subtotal),
            'total' => $money($creditNote->total),
            'paid' => null,
            'credited' => null,
            'balance' => null,
            'balance_label' => 'Balance due',
            'notes' => null,
            'show_tax' => $showTax,
            'show_sac' => $creditNote->lines->contains(fn (CreditNoteLine $line): bool => filled($line->sac_code)),
        ];
    }
}

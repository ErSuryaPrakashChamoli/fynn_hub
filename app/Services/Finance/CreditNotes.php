<?php

namespace App\Services\Finance;

use App\Enums\InvoiceStatus;
use App\Enums\TaxMode;
use App\Models\CreditNote;
use App\Models\CreditNoteLine;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Credit notes against issued invoices: for a discount agreed later, work
 * not delivered or a correction. Each takes back taxable value from the
 * invoice's lines, taxed at their rates with the invoice's place of supply,
 * is numbered in its own series (per financial year under GST) and lowers
 * what the client owes. Never more than the invoice's total is credited.
 */
class CreditNotes
{
    public function __construct(
        private InvoiceCalculator $calculator,
        private InvoiceNumbering $numbering,
        private AuditLogger $audit,
    ) {}

    /**
     * What each line can still give back: its taxable value less earlier
     * credit notes, in minor units, by line ID.
     *
     * @return array<int, int>
     */
    public function creditable(Invoice $invoice): array
    {
        $lines = $invoice->lines()->get();
        $credited = CreditNoteLine::query()
            ->whereIn('invoice_line_id', $lines->modelKeys())
            ->selectRaw('invoice_line_id, SUM(amount) as total')
            ->groupBy('invoice_line_id')
            ->toBase()
            ->pluck('total', 'invoice_line_id');

        return $lines->mapWithKeys(fn (InvoiceLine $line): array => [
            $line->getKey() => max(0, Invoice::toMinor($line->amount) - Invoice::toMinor($credited[$line->getKey()] ?? 0)),
        ])->all();
    }

    /**
     * The last day a credit note may be issued against a GST invoice: 30
     * November after the end of the financial year of the invoice (section
     * 34(2) of the CGST Act; earlier if the annual return is filed before).
     * Null when no such limit applies.
     */
    public function deadline(Invoice $invoice): ?CarbonImmutable
    {
        if ($invoice->tax_mode !== TaxMode::Gst || $invoice->issue_date === null) {
            return null;
        }

        $issued = CarbonImmutable::parse($invoice->issue_date->toDateString());
        $financialYearStart = $issued->month >= 4 ? $issued->year : $issued->year - 1;

        return CarbonImmutable::create($financialYearStart + 1, 11, 30);
    }

    /**
     * Issue a credit note taking back the given taxable value from lines of
     * the invoice. Retried after a deadlock, which two credit notes taking
     * the first number of a new series can meet.
     *
     * @param  array<int|string, mixed>  $amounts  invoice line ID => taxable value to take back
     */
    public function issue(Invoice $invoice, array $amounts, string $reason, ?User $actor = null): CreditNote
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Give the reason for the credit note.']);
        }

        $wanted = $this->amounts($amounts);
        $profile = BillingProfile::for($invoice->organization ?? TenantContext::organization());

        if ($profile->creditNotePrefix === $profile->invoicePrefix) {
            throw ValidationException::withMessages(['invoice' => 'Choose a credit note prefix different from the invoice prefix in Billing settings, so credit notes have their own numbers.']);
        }

        return DB::transaction(function () use ($invoice, $wanted, $reason, $profile, $actor): CreditNote {
            $locked = Invoice::query()->whereKey($invoice->getKey())->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, [InvoiceStatus::Issued, InvoiceStatus::Paid], true)) {
                throw ValidationException::withMessages(['invoice' => 'Credit notes are issued only against an issued invoice.']);
            }

            $today = CarbonImmutable::today(TenantContext::timezone());
            $deadline = $this->deadline($locked);

            if ($deadline !== null && $today->toDateString() > $deadline->toDateString()) {
                throw ValidationException::withMessages(['invoice' => 'Under GST, a credit note for this invoice had to be issued by '.$deadline->format('d M Y').'.']);
            }

            $lines = $locked->lines()->get()->keyBy('id');
            $creditable = $this->creditable($locked);

            foreach ($wanted as $lineId => $minor) {
                if (! array_key_exists($lineId, $creditable)) {
                    throw ValidationException::withMessages(['lines' => 'A line does not belong to this invoice.']);
                }

                if ($minor > $creditable[$lineId]) {
                    throw ValidationException::withMessages(['lines' => 'No more than '.$locked->currency.' '.Invoicing::decimal($creditable[$lineId]).' can still be credited on "'.$lines[$lineId]->description.'".']);
                }
            }

            $calculation = $this->calculator->calculate(
                $locked->tax_mode,
                $locked->seller['state_code'] ?? null,
                $locked->place_of_supply,
                (string) ($locked->seller['tax_label'] ?? 'Tax'),
                array_map(fn (int $lineId, int $minor): array => [
                    'quantity' => 1,
                    'unit_price' => Invoicing::decimal($minor),
                    'tax_rate' => $lines[$lineId]->tax_rate,
                ], array_keys($wanted), $wanted),
            );
            $credited = Invoice::toMinor($locked->amount_credited) + $calculation['total'];

            if ($credited > Invoice::toMinor($locked->total)) {
                throw ValidationException::withMessages(['lines' => 'Credit notes cannot take back more than the invoice total.']);
            }

            $number = $this->numbering->next($locked->organization_id, $profile->creditNotePrefix, $this->numbering->period($today, $locked->tax_mode));

            $note = CreditNote::query()->create([
                'organization_id' => $locked->organization_id,
                'workspace_id' => $locked->workspace_id,
                'invoice_id' => $locked->getKey(),
                'number' => $number,
                'issue_date' => $today->toDateString(),
                'reason' => mb_substr($reason, 0, 500),
                'currency' => $locked->currency,
                'tax_mode' => $locked->tax_mode,
                'place_of_supply' => $locked->place_of_supply,
                'subtotal' => Invoicing::decimal($calculation['subtotal']),
                'tax_total' => Invoicing::decimal($calculation['tax']),
                'total' => Invoicing::decimal($calculation['total']),
                'tax_breakdown' => array_map(fn (array $row): array => [...$row, 'amount' => Invoicing::decimal($row['amount'])], $calculation['breakdown']),
                'seller' => $locked->seller,
                'buyer' => $locked->buyer,
                'issued_by_user_id' => $actor?->getKey(),
            ]);

            foreach (array_keys($wanted) as $index => $lineId) {
                $note->lines()->create([
                    'organization_id' => $locked->organization_id,
                    'invoice_line_id' => $lineId,
                    'description' => $lines[$lineId]->description,
                    'sac_code' => $lines[$lineId]->sac_code,
                    'tax_rate' => $lines[$lineId]->tax_rate,
                    'amount' => Invoicing::decimal($calculation['lines'][$index]['amount']),
                    'tax_amount' => Invoicing::decimal($calculation['lines'][$index]['tax']),
                ]);
            }

            $locked->forceFill([
                'amount_credited' => Invoicing::decimal($credited),
                'status' => Invoice::toMinor($locked->amount_paid) + $credited >= Invoice::toMinor($locked->total) ? InvoiceStatus::Paid : InvoiceStatus::Issued,
            ])->save();

            $this->audit->log('credit_note.issued', "Issued credit note {$number} against invoice {$locked->number} for {$locked->currency} {$note->total}", $note, [
                'invoice' => $locked->number,
                'currency' => $locked->currency,
                'total' => $note->total,
                'reason' => $note->reason,
            ], $actor);

            return $note;
        }, attempts: 3);
    }

    /**
     * The amounts asked for, in minor units, without blanks and zeros.
     *
     * @param  array<int|string, mixed>  $amounts
     * @return array<int, int>
     */
    private function amounts(array $amounts): array
    {
        $wanted = [];

        foreach ($amounts as $lineId => $amount) {
            if (blank($amount)) {
                continue;
            }

            try {
                $minor = InvoiceCalculator::hundredths($amount);
            } catch (InvalidArgumentException) {
                throw ValidationException::withMessages(['lines' => 'Enter each amount as a number.']);
            }

            if ($minor < 0) {
                throw ValidationException::withMessages(['lines' => 'Amounts cannot be below zero.']);
            }

            if ($minor > 0) {
                $wanted[(int) $lineId] = $minor;
            }
        }

        if ($wanted === []) {
            throw ValidationException::withMessages(['lines' => 'Enter an amount to credit on at least one line.']);
        }

        return $wanted;
    }
}

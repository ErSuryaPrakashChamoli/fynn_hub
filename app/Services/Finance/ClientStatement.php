<?php

namespace App\Services\Finance;

use App\Enums\InvoiceStatus;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\Workspace;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;

/**
 * A client's account over a period, in one currency: the balance brought
 * forward, each invoice issued, payment received and credit note issued in
 * date order with the running balance, the balance carried forward, and
 * what is owed at the end, aged by days past due. Drafts and void invoices
 * are left out: nothing was owed on them. The aged amounts add up to the
 * balance carried forward.
 */
class ClientStatement
{
    /**
     * Ageing buckets, in order.
     *
     * @var array<string, string>
     */
    public const array Buckets = [
        'not_due' => 'Not yet due',
        'days_1_30' => '1–30 days',
        'days_31_60' => '31–60 days',
        'days_61_90' => '61–90 days',
        'over_90' => 'Over 90 days',
        'credit' => 'In credit',
    ];

    /**
     * @return array{
     *     currency: string,
     *     opening: float,
     *     entries: list<array{date: CarbonImmutable, kind: string, reference: string, description: string, debit: float, credit: float, balance: float}>,
     *     closing: float,
     *     ageing: array<string, float>,
     *     outstanding: list<array{number: string, issue_date: CarbonImmutable, due_date: ?CarbonImmutable, days_overdue: int, balance: float, bucket: string}>,
     * }
     */
    public function for(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $to, ?string $currency = null): array
    {
        $currency ??= BillingProfile::for(TenantContext::organization())->currency;
        $from = $from->startOfDay();
        $to = $to->startOfDay();

        $invoices = Invoice::query()
            ->where('workspace_id', $workspace->getKey())
            ->where('currency', $currency)
            ->whereIn('status', [InvoiceStatus::Issued, InvoiceStatus::Paid])
            ->whereDate('issue_date', '<=', $to->toDateString())
            ->with([
                'payments' => fn ($query) => $query->whereDate('received_on', '<=', $to->toDateString()),
                'creditNotes' => fn ($query) => $query->whereDate('issue_date', '<=', $to->toDateString()),
            ])
            ->orderBy('issue_date')
            ->orderBy('id')
            ->get();

        $events = [];
        $ageing = array_fill_keys(array_keys(self::Buckets), 0);
        $outstanding = [];

        foreach ($invoices as $invoice) {
            $issued = CarbonImmutable::parse($invoice->issue_date->toDateString());
            $events[] = [$issued, 0, $invoice->getKey(), 'Invoice', (string) $invoice->number, $this->invoiceDescription($invoice), Invoice::toMinor($invoice->total)];
            $balance = Invoice::toMinor($invoice->total);

            foreach ($invoice->payments as $payment) {
                /** @var InvoicePayment $payment */
                $events[] = [CarbonImmutable::parse($payment->received_on->toDateString()), 1, $payment->getKey(), 'Payment', (string) $invoice->number, trim('Received, '.$payment->method->getLabel().' '.($payment->reference ?? '')), -Invoice::toMinor($payment->amount)];
                $balance -= Invoice::toMinor($payment->amount);
            }

            foreach ($invoice->creditNotes as $note) {
                /** @var CreditNote $note */
                $events[] = [CarbonImmutable::parse($note->issue_date->toDateString()), 2, $note->getKey(), 'Credit note', (string) $note->number, 'Against invoice '.$invoice->number, -Invoice::toMinor($note->total)];
                $balance -= Invoice::toMinor($note->total);
            }

            if ($balance === 0) {
                continue;
            }

            $due = $invoice->due_date === null ? null : CarbonImmutable::parse($invoice->due_date->toDateString());
            $daysOverdue = $due !== null && $due->lt($to) ? (int) $due->diffInDays($to) : 0;
            $bucket = $balance < 0 ? 'credit' : $this->bucket($daysOverdue);
            $ageing[$bucket] += $balance;

            if ($balance > 0) {
                $outstanding[] = ['number' => (string) $invoice->number, 'issue_date' => $issued, 'due_date' => $due, 'days_overdue' => $daysOverdue, 'balance' => $this->major($balance), 'bucket' => $bucket];
            }
        }

        usort($events, fn (array $a, array $b): int => [$a[0]->toDateString(), $a[1], $a[2]] <=> [$b[0]->toDateString(), $b[1], $b[2]]);

        $opening = 0;
        $running = 0;
        $entries = [];

        foreach ($events as [$date, , , $kind, $reference, $description, $amount]) {
            if ($date->lt($from)) {
                $opening += $amount;
                $running += $amount;

                continue;
            }

            $running += $amount;
            $entries[] = [
                'date' => $date,
                'kind' => $kind,
                'reference' => $reference,
                'description' => $description,
                'debit' => $amount > 0 ? $this->major($amount) : 0.0,
                'credit' => $amount < 0 ? $this->major(-$amount) : 0.0,
                'balance' => $this->major($running),
            ];
        }

        return [
            'currency' => $currency,
            'opening' => $this->major($opening),
            'entries' => $entries,
            'closing' => $this->major($running),
            'ageing' => array_map($this->major(...), $ageing),
            'outstanding' => $outstanding,
        ];
    }

    public function bucket(int $daysOverdue): string
    {
        return match (true) {
            $daysOverdue <= 0 => 'not_due',
            $daysOverdue <= 30 => 'days_1_30',
            $daysOverdue <= 60 => 'days_31_60',
            $daysOverdue <= 90 => 'days_61_90',
            default => 'over_90',
        };
    }

    private function major(int $minor): float
    {
        return $minor / 100;
    }

    private function invoiceDescription(Invoice $invoice): string
    {
        $due = $invoice->due_date === null ? '' : ', due '.$invoice->due_date->format('d M Y');

        return ($invoice->period_start === null ? 'Invoice' : 'Retainer for '.$invoice->period_start->format('F Y')).$due;
    }
}

<?php

namespace Database\Seeders\Demo;

use App\Enums\ExpenseCategory;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Project;
use App\Services\Finance\CreditNotes;
use App\Services\Finance\Invoicing;
use Carbon\CarbonImmutable;

/**
 * Finance: invoices from agreements, the proposal and the project, with
 * payments, a credit note, one overdue, and expenses.
 */
class FinanceSeeder extends DemoModuleSeeder
{
    public function guide(): array
    {
        return [
            'Finance → Invoices' => 'Paid, part paid, overdue and draft GST invoices; this month\'s retainers wait as drafts',
            'Finance → Credit Notes, Expenses' => 'A credit note on an invoice, and costs with and without a client',
            'Finance → Profitability, Utilisation, Team costs and capacity' => 'What each client brought in, against people\'s time and expenses',
        ];
    }

    public function run(): void
    {
        $invoicing = app(Invoicing::class);
        $by = $this->member('owner');
        $thisMonth = CarbonImmutable::parse($this->date(0))->startOfMonth();
        $lastMonth = $thisMonth->subMonth();
        $before = $thisMonth->subMonths(2);

        // UrbanNest became a client a month ago; its first invoices follow.
        $won = $this->daysAgo(31, '12:00')->max($lastMonth->addDay()->setTime(8, 0));

        // Numbers follow the order of issue, so go through time in order.
        $steps = [
            [$before->addDay()->setTime(5, 0), function () use ($invoicing, $before, $by): void {
                $invoicing->prepareRetainers($before, $by);
                $this->issueRetainers($before, [self::LendingClient, self::RetailClient]);
            }],
            [$before->addDays(13)->setTime(6, 0), fn () => $this->payAll($before, 'NEFT-SAMPLE-1')],
            [$lastMonth->addDay()->setTime(5, 0), function () use ($invoicing, $lastMonth, $by): void {
                $invoicing->prepareRetainers($lastMonth, $by);
                $this->issueRetainers($lastMonth, [self::LendingClient, self::RetailClient]);
            }],
            [$lastMonth->addDays(9)->setTime(6, 0), fn () => $this->creditOneCreative($lastMonth)],
            [$lastMonth->addDays(14)->setTime(6, 0), fn () => $this->payAll($lastMonth, 'NEFT-SAMPLE-2', only: [self::LendingClient])],
            [$won, fn () => $this->firstInvoices([$before, $lastMonth])],
            [$won->addDays(9), fn () => $this->payAll($lastMonth, 'NEFT-SAMPLE-3', only: [self::NewClient])],
        ];
        usort($steps, fn (array $one, array $other): int => $one[0] <=> $other[0]);

        foreach ($steps as [$moment, $work]) {
            $this->at($moment, $work);
        }

        // This month's: drafts to check and issue.
        $invoicing->prepareRetainers($thisMonth, $by);

        $this->expenses();
    }

    /**
     * @param  list<string>  $only  client slugs
     */
    private function issueRetainers(CarbonImmutable $month, array $only): void
    {
        foreach ($this->retainers($month, InvoiceStatus::Draft, $only) as $invoice) {
            app(Invoicing::class)->issue($invoice, 15, $this->member('owner'));
        }
    }

    /**
     * @param  list<string>|null  $only
     */
    private function payAll(CarbonImmutable $month, string $reference, ?array $only = null): void
    {
        foreach ($this->retainers($month, InvoiceStatus::Issued, $only) as $invoice) {
            app(Invoicing::class)->recordPayment($invoice, Invoicing::decimal($invoice->balanceMinor()), CarbonImmutable::parse($this->date(0)), PaymentMethod::BankTransfer, $reference, actor: $this->member('owner'));
        }
    }

    /**
     * @param  list<string>|null  $only
     * @return iterable<Invoice>
     */
    private function retainers(CarbonImmutable $month, InvoiceStatus $status, ?array $only): iterable
    {
        return Invoice::query()
            ->whereDate('period_start', $month->toDateString())
            ->where('status', $status)
            ->when($only !== null, fn ($query) => $query->whereRelation('workspace', fn ($query) => $query->whereIn('slug', $only)))
            ->orderBy('id')
            ->get();
    }

    private function creditOneCreative(CarbonImmutable $month): void
    {
        $invoice = Invoice::query()->whereDate('period_start', $month->toDateString())->where('status', InvoiceStatus::Issued)
            ->whereRelation('workspace', 'slug', self::LendingClient)->orderBy('id')->firstOrFail();

        app(CreditNotes::class)->issue($invoice, [$invoice->lines()->firstOrFail()->getKey() => 1500], 'One ad creative was not delivered.', $this->member('owner'));
    }

    /**
     * UrbanNest's: the one-time work of its accepted proposal, half paid up
     * front, and the monthly fees so far.
     *
     * @param  list<CarbonImmutable>  $months
     */
    private function firstInvoices(array $months): void
    {
        $invoice = Invoice::query()->whereNull('period_start')->where('status', InvoiceStatus::Draft)
            ->whereRelation('workspace', 'slug', self::NewClient)->orderBy('id')->firstOrFail();
        $invoicing = app(Invoicing::class);
        $issued = $invoicing->issue($invoice, 45, $this->member('owner'));
        $invoicing->recordPayment($issued, Invoicing::decimal(intdiv($issued->balanceMinor(), 2)), CarbonImmutable::parse($this->date(0)), PaymentMethod::Upi, 'UPI-SAMPLE-1', 'Half up front', $this->member('owner'));

        foreach ($months as $month) {
            $this->issueRetainers($month, [self::NewClient]);
        }
    }

    private function expenses(): void
    {
        $project = Project::query()->where('workspace_id', $this->client(self::NewClient)->getKey())->firstOrFail();

        foreach ([
            [40, null, null, ExpenseCategory::Software, 'Design and scheduling tools', 'Sample Software', 6500, 1170, false],
            [33, self::RetailClient, null, ExpenseCategory::Production, 'Food photography, half a day', 'Sample Studio', 14000, 2520, true],
            [19, self::NewClient, $project, ExpenseCategory::StockMedia, 'Interior photographs', 'Sample Stock', 4200, 756, true],
            [11, self::LendingClient, null, ExpenseCategory::Freelancers, 'Marathi translation of four ads', 'Sample Translator', 3000, 0, false],
            [6, null, null, ExpenseCategory::Travel, 'Client visit to Bengaluru', 'Sample Airline', 8900, 445, false],
        ] as [$daysAgo, $client, $for, $category, $description, $vendor, $amount, $tax, $billable]) {
            Expense::query()->create([
                'workspace_id' => $client === null ? null : $this->client($client)->getKey(),
                'project_id' => $for?->getKey(),
                'category' => $category,
                'description' => $description,
                'vendor' => $vendor,
                'spent_on' => $this->date($daysAgo),
                'currency' => 'INR',
                'amount' => $amount,
                'tax_amount' => $tax,
                'billable' => $billable,
                'created_by_user_id' => $this->member('owner')->getKey(),
            ]);
        }
    }
}

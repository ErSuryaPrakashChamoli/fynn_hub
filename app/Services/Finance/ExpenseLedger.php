<?php

namespace App\Services\Finance;

use App\Models\Expense;
use App\Models\Invoice;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Content\Scanning\UploadScans;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Expenses and their receipts: billable expenses are charged on to the
 * client at cost, one line each, on one of the client's draft invoices;
 * receipts are served only through an audited download once their
 * malware scan passes, and removed with their expense.
 */
class ExpenseLedger
{
    public function __construct(private Invoicing $invoicing, private AuditLogger $audit, private UploadScans $scans) {}

    /**
     * The client's billable expenses in the invoice's currency that are on
     * no invoice yet.
     *
     * @return Collection<int, Expense>
     */
    public function billableFor(Invoice $invoice): Collection
    {
        return Expense::query()
            ->unbilled()
            ->where('workspace_id', $invoice->workspace_id)
            ->where('currency', $invoice->currency)
            ->orderBy('spent_on')
            ->orderBy('id')
            ->get();
    }

    /**
     * Adds a line per expense to a draft, at what the expense cost less
     * the tax claimed back, taxed at the organization's default rate.
     *
     * @param  list<int|string>  $expenseIds
     * @return int the expenses added
     */
    public function addToInvoice(Invoice $draft, array $expenseIds, ?User $actor = null): int
    {
        $expenseIds = array_values(array_unique(array_map(intval(...), $expenseIds)));

        if ($expenseIds === []) {
            throw ValidationException::withMessages(['expenses' => 'Choose at least one expense.']);
        }

        return DB::transaction(function () use ($draft, $expenseIds, $actor): int {
            $invoice = Invoice::query()->whereKey($draft->getKey())->lockForUpdate()->firstOrFail();

            if (! $invoice->isEditable()) {
                throw ValidationException::withMessages(['expenses' => 'Expenses can only be added to a draft invoice.']);
            }

            $expenses = Expense::query()->whereKey($expenseIds)->lockForUpdate()->orderBy('spent_on')->orderBy('id')->get();
            $unsuitable = $expenses->count() !== count($expenseIds) || $expenses->contains(fn (Expense $expense): bool => ! $expense->billable
                || $expense->isBilled()
                || $expense->workspace_id !== $invoice->workspace_id
                || $expense->currency !== $invoice->currency);

            if ($unsuitable) {
                throw ValidationException::withMessages(['expenses' => 'Choose billable expenses of this client, in the invoice\'s currency, that are on no invoice yet.']);
            }

            $profile = BillingProfile::for(TenantContext::organization());
            $position = (int) $invoice->lines()->max('position');

            foreach ($expenses as $expense) {
                $line = $invoice->lines()->create([
                    'position' => ++$position,
                    'description' => mb_substr($expense->description.(filled($expense->vendor) ? ' ('.$expense->vendor.')' : '').', '.$expense->spent_on->format('d M Y'), 0, 500),
                    'sac_code' => $profile->defaultSacCode,
                    'quantity' => 1,
                    'unit_price' => Invoicing::decimal($expense->rebillMinor()),
                    'tax_rate' => $profile->defaultTaxRate,
                ]);
                $expense->forceFill(['invoice_line_id' => $line->getKey()])->save();
            }

            $this->invoicing->recalculate($invoice);
            $this->audit->log('invoice.expenses_added', 'Expenses added to invoice '.$invoice->name, $invoice, ['expenses' => $expenses->modelKeys()], $actor);

            return $expenses->count();
        });
    }

    /**
     * @throws ValidationException when the receipt has not passed its malware scan
     */
    public function downloadReceipt(Expense $expense, User $user): StreamedResponse
    {
        abort_if(blank($expense->receipt_path) || blank($expense->receipt_disk), 404);

        $this->scans->ensureUsable($expense);

        $this->audit->log('expense.receipt_downloaded', "Receipt for \"{$expense->description}\" downloaded", $expense, user: $user);

        return Storage::disk($expense->receipt_disk)->download($expense->receipt_path, $expense->receipt_name ?? basename($expense->receipt_path));
    }
}

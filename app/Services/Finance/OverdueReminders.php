<?php

namespace App\Services\Finance;

use App\Models\ClientContact;
use App\Models\Invoice;
use App\Notifications\InvoiceReminder;
use App\Services\Audit\AuditLogger;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Reminds clients of the current organization's overdue invoices, when its
 * billing settings ask for it: 1, 7, 14 and 30 days after the due date,
 * while a balance is unpaid. A missed day sends one reminder for the latest
 * step reached, never a burst. Reminders go to the client's portal users
 * and primary contacts; an invoice with nobody to remind is left alone.
 */
class OverdueReminders
{
    /**
     * Days after the due date on which a reminder goes.
     *
     * @var list<int>
     */
    public const array Steps = [1, 7, 14, 30];

    public function __construct(private Invoicing $invoicing, private AuditLogger $audit) {}

    /**
     * @return int the reminders sent
     */
    public function run(): int
    {
        $organization = TenantContext::organization();
        $profile = BillingProfile::for($organization);

        if (! $profile->sendsOverdueReminders) {
            return 0;
        }

        $timezone = TenantContext::timezone();
        $today = CarbonImmutable::today($timezone);
        $sent = 0;

        Invoice::query()
            ->overdue()
            ->where('reminders_sent', '<', count(self::Steps))
            ->orderBy('id')
            ->each(function (Invoice $invoice) use ($timezone, $today, $profile, &$sent): void {
                $step = $this->stepReached((int) CarbonImmutable::parse($invoice->due_date->toDateString(), $timezone)->diffInDays($today));

                if ($step <= $invoice->reminders_sent || $invoice->balanceMinor() <= 0) {
                    return;
                }

                $users = $this->invoicing->clientUsers($invoice);
                $addresses = $this->primaryContactAddresses($invoice, $users->pluck('email')->map(fn (string $email): string => mb_strtolower($email))->all());

                if ($users->isEmpty() && $addresses === []) {
                    return;
                }

                $claimed = DB::transaction(function () use ($invoice, $step): bool {
                    $locked = Invoice::query()->lockForUpdate()->findOrFail($invoice->getKey());

                    if ($locked->reminders_sent >= $step) {
                        return false;
                    }

                    $locked->forceFill(['reminders_sent' => $step, 'last_reminded_at' => now()])->save();

                    return true;
                });

                if (! $claimed) {
                    return;
                }

                $seller = $profile->legalName ?? (string) TenantContext::organization()?->name;
                $url = route('filament.admin.resources.invoices.view', ['tenant' => TenantContext::organization()?->slug, 'record' => $invoice->getKey()]);

                Notification::send($users, new InvoiceReminder($invoice, $seller, $profile->paymentInstructions, $url));

                foreach ($addresses as $address) {
                    Notification::route('mail', $address)->notify(new InvoiceReminder($invoice, $seller, $profile->paymentInstructions, null));
                }

                $recipients = $users->count() + count($addresses);
                $this->audit->log('invoice.reminder_sent', "Reminded {$recipients} recipient(s) that invoice {$invoice->number} is overdue", $invoice, ['reminder' => $step, 'recipients' => $recipients]);
                $sent++;
            });

        return $sent;
    }

    /**
     * How many reminder steps an invoice this many days overdue has reached.
     */
    private function stepReached(int $daysOverdue): int
    {
        return count(array_filter(self::Steps, fn (int $step): bool => $daysOverdue >= $step));
    }

    /**
     * The client's primary contacts' email addresses, less those already
     * reached as portal users.
     *
     * @param  list<string>  $alreadyReached
     * @return list<string>
     */
    private function primaryContactAddresses(Invoice $invoice, array $alreadyReached): array
    {
        return ClientContact::query()
            ->where('workspace_id', $invoice->workspace_id)
            ->where('is_primary', true)
            ->get()
            ->map(fn (ClientContact $contact): string => mb_strtolower(trim((string) $contact->email)))
            ->filter(fn (string $address): bool => filter_var($address, FILTER_VALIDATE_EMAIL) !== false && ! in_array($address, $alreadyReached, true))
            ->unique()
            ->values()
            ->all();
    }
}

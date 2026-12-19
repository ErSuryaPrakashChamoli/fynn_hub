<?php

namespace App\Services\Finance;

use App\Enums\AgreementStatus;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Enums\TaxMode;
use App\Enums\UserRole;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\InvoicePayment;
use App\Models\Membership;
use App\Models\ProposalLine;
use App\Models\ServiceAgreement;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\InvoiceNotification;
use App\Services\Audit\AuditLogger;
use App\Support\Finance\Gstin;
use App\Support\Finance\GstStates;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * An invoice's life: drafts (by hand, or one per active retainer and
 * month, with the client's agreed additional charges as lines), issuing (numbered, dated, the parties' details kept as they
 * were), payments, voiding, and sending to the client. Issued invoices
 * never change: they only receive payments, or are voided while nothing
 * has been paid against them.
 */
class Invoicing
{
    public function __construct(
        private InvoiceCalculator $calculator,
        private InvoiceNumbering $numbering,
        private AuditLogger $audit,
    ) {}

    /**
     * A draft for each active agreement with a monthly fee that has no
     * invoice for the month yet (a voided one does not count).
     *
     * @return int the drafts created
     */
    public function prepareRetainers(CarbonImmutable $month, ?User $actor = null): int
    {
        $month = $month->startOfMonth();
        $profile = $this->profile();
        $created = 0;

        ServiceAgreement::query()
            ->activeIn($month)
            ->where('monthly_fee', '>', 0)
            ->with(['service', 'workspace'])
            ->orderBy('id')
            ->each(function (ServiceAgreement $agreement) use ($month, $profile, $actor, &$created): void {
                DB::transaction(function () use ($agreement, $month, $profile, $actor, &$created): void {
                    ServiceAgreement::query()->whereKey($agreement->getKey())->lockForUpdate()->first();

                    $invoiced = Invoice::query()
                        ->where('service_agreement_id', $agreement->getKey())
                        ->whereDate('period_start', $month->toDateString())
                        ->where('status', '!=', InvoiceStatus::Void)
                        ->exists();

                    if ($invoiced) {
                        return;
                    }

                    $invoice = Invoice::query()->create([
                        'workspace_id' => $agreement->workspace_id,
                        'service_agreement_id' => $agreement->getKey(),
                        'period_start' => $month->toDateString(),
                        'status' => InvoiceStatus::Draft,
                        'currency' => $agreement->currency ?: $profile->currency,
                        'tax_mode' => $profile->taxMode,
                        'place_of_supply' => $this->defaultPlaceOfSupply($agreement->workspace, $profile),
                        'created_by_user_id' => $actor?->getKey(),
                    ]);
                    $invoice->lines()->create([
                        'service_agreement_id' => $agreement->getKey(),
                        'position' => 1,
                        'description' => mb_substr($agreement->name.' — '.$month->format('F Y'), 0, 500),
                        'sac_code' => $profile->defaultSacCode,
                        'quantity' => 1,
                        'unit_price' => $agreement->monthly_fee,
                        'tax_rate' => $profile->defaultTaxRate,
                    ]);
                    $this->recalculate($invoice);
                    $created++;
                });
            });

        return $created;
    }

    /**
     * A draft invoice for the client with the given lines, priced with the
     * organization's default tax rate and SAC code unless a line sets them.
     *
     * @param  list<array{description: string, quantity?: int|float|string, unit_price: int|float|string, sac_code?: ?string, tax_rate?: int|float|string|null}>  $lines
     */
    public function draft(Workspace $workspace, array $lines, ?User $actor = null, ?string $currency = null): Invoice
    {
        $profile = $this->profile();

        $invoice = Invoice::query()->create([
            'workspace_id' => $workspace->getKey(),
            'status' => InvoiceStatus::Draft,
            'currency' => $currency ?: $profile->currency,
            'tax_mode' => $profile->taxMode,
            'place_of_supply' => $this->defaultPlaceOfSupply($workspace, $profile),
            'created_by_user_id' => $actor?->getKey(),
        ]);

        foreach (array_values($lines) as $index => $line) {
            $invoice->lines()->create([
                'position' => $index + 1,
                'description' => mb_substr($line['description'], 0, 500),
                'sac_code' => $line['sac_code'] ?? $profile->defaultSacCode,
                'quantity' => $line['quantity'] ?? 1,
                'unit_price' => $line['unit_price'],
                'tax_rate' => $line['tax_rate'] ?? $profile->defaultTaxRate,
            ]);
        }

        return $this->recalculate($invoice);
    }

    /**
     * The additional charges agreed with the invoice's client, in the
     * invoice's currency, from agreements that came into force (active,
     * paused or ended), keyed "agreement id:position".
     *
     * @return array<string, array{agreement: ServiceAgreement, description: string, amount: string}>
     */
    public function agreedCharges(Invoice $invoice): array
    {
        $profile = $this->profile();
        $charges = [];

        ServiceAgreement::query()
            ->where('workspace_id', $invoice->workspace_id)
            ->whereIn('status', [AgreementStatus::Active, AgreementStatus::Paused, AgreementStatus::Ended])
            ->with('service')
            ->orderBy('id')
            ->get()
            ->filter(fn (ServiceAgreement $agreement): bool => ($agreement->currency ?: $profile->currency) === $invoice->currency)
            ->each(function (ServiceAgreement $agreement) use (&$charges): void {
                foreach (array_values($agreement->additional_charges ?? []) as $position => $charge) {
                    if (filled($charge['description'] ?? null) && is_numeric($charge['amount'] ?? null)) {
                        $charges[$agreement->getKey().':'.$position] = [
                            'agreement' => $agreement,
                            'description' => mb_substr(trim((string) $charge['description']), 0, 200),
                            'amount' => self::decimal(Invoice::toMinor($charge['amount'])),
                        ];
                    }
                }
            });

        return $charges;
    }

    /**
     * Bill an agreed additional charge on a draft: a line at the agreed
     * price, for the quantity used.
     */
    public function addAgreedCharge(Invoice $draft, string $chargeKey, mixed $quantity, ?User $actor = null): InvoiceLine
    {
        if (! is_numeric($quantity) || (float) $quantity <= 0 || (float) $quantity > 1000) {
            throw ValidationException::withMessages(['quantity' => 'Give a quantity above 0, up to 1,000.']);
        }

        return DB::transaction(function () use ($draft, $chargeKey, $quantity, $actor): InvoiceLine {
            $invoice = Invoice::query()->whereKey($draft->getKey())->lockForUpdate()->firstOrFail();

            if (! $invoice->isEditable()) {
                throw ValidationException::withMessages(['charge' => 'Charges can only be added to a draft invoice.']);
            }

            $charge = $this->agreedCharges($invoice)[$chargeKey] ?? null;

            if ($charge === null) {
                throw ValidationException::withMessages(['charge' => 'Choose a charge agreed with this client, in the invoice\'s currency.']);
            }

            $profile = $this->profile();
            $line = $invoice->lines()->create([
                'service_agreement_id' => $charge['agreement']->getKey(),
                'position' => (int) $invoice->lines()->max('position') + 1,
                'description' => mb_substr($charge['description'].' ('.$charge['agreement']->name.')', 0, 500),
                'sac_code' => $profile->defaultSacCode,
                'quantity' => $quantity,
                'unit_price' => $charge['amount'],
                'tax_rate' => $profile->defaultTaxRate,
            ]);

            $this->recalculate($invoice);
            $this->audit->log('invoice.agreed_charge_added', "Agreed charge \"{$charge['description']}\" added to invoice {$invoice->name}", $invoice, ['service_agreement_id' => $charge['agreement']->getKey(), 'quantity' => (float) $quantity], $actor);

            return $line;
        });
    }

    /**
     * Where a new invoice for the client is supplied: the state of the
     * client's GSTIN, else the seller's own state.
     */
    public function defaultPlaceOfSupply(?Workspace $workspace, ?BillingProfile $profile = null): ?string
    {
        $profile ??= $this->profile();

        if ($profile->taxMode !== TaxMode::Gst) {
            return null;
        }

        return Gstin::stateCode($workspace?->tax_id) ?? $profile->stateCode;
    }

    /**
     * Works out a draft's line amounts, tax and totals from its lines and
     * the organization's current tax settings.
     */
    public function recalculate(Invoice $invoice): Invoice
    {
        if (! $invoice->isEditable()) {
            throw ValidationException::withMessages(['invoice' => 'Only a draft invoice can change.']);
        }

        $profile = $this->profile();
        $lines = $invoice->lines()->get();

        try {
            $result = $this->calculator->calculate($profile->taxMode, $profile->stateCode, $invoice->place_of_supply, $profile->taxLabel, $lines
                ->map(fn ($line): array => ['quantity' => $line->quantity, 'unit_price' => $line->unit_price, 'tax_rate' => $line->tax_rate])
                ->all());
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['lines' => $exception->getMessage()]);
        }

        foreach ($lines->values() as $index => $line) {
            $line->forceFill([
                'tax_rate' => $profile->taxMode === TaxMode::None ? 0 : $line->tax_rate,
                'amount' => self::decimal($result['lines'][$index]['amount']),
                'tax_amount' => self::decimal($result['lines'][$index]['tax']),
            ])->save();
        }

        $invoice->forceFill([
            'tax_mode' => $profile->taxMode,
            'place_of_supply' => $profile->taxMode === TaxMode::Gst ? $invoice->place_of_supply : null,
            'subtotal' => self::decimal($result['subtotal']),
            'tax_total' => self::decimal($result['tax']),
            'total' => self::decimal($result['total']),
            'tax_breakdown' => array_map(fn (array $row): array => [...$row, 'amount' => self::decimal($row['amount'])], $result['breakdown']),
        ])->save();

        return $invoice;
    }

    /**
     * Numbers and dates a draft, keeps the seller's and buyer's details as
     * they are now, and fixes it. Retried after a deadlock, which two
     * invoices taking the first number of a new series can still meet.
     */
    public function issue(Invoice $draft, int $dueInDays, ?User $actor = null): Invoice
    {
        return DB::transaction(function () use ($draft, $dueInDays, $actor): Invoice {
            $invoice = Invoice::query()->whereKey($draft->getKey())->lockForUpdate()->firstOrFail();

            if ($invoice->status !== InvoiceStatus::Draft) {
                throw ValidationException::withMessages(['invoice' => 'This invoice has already been issued.']);
            }

            $profile = $this->profile();
            $missing = $profile->missing();

            if ($missing !== []) {
                throw ValidationException::withMessages(['invoice' => 'Complete your billing settings first: '.implode(', ', $missing).'.']);
            }

            if ($profile->taxMode === TaxMode::Gst && ! GstStates::exists($invoice->place_of_supply)) {
                throw ValidationException::withMessages(['place_of_supply' => 'Choose the place of supply.']);
            }

            $clientTaxId = $invoice->workspace?->tax_id;

            if ($profile->taxMode === TaxMode::Gst && filled($clientTaxId) && $invoice->place_of_supply !== GstStates::OutsideIndia && ! Gstin::isValid($clientTaxId)) {
                throw ValidationException::withMessages(['invoice' => 'The client\'s tax ID is not a valid GSTIN. Correct it on the client\'s profile, or clear it for a client without GST registration.']);
            }

            $this->recalculate($invoice);

            if (Invoice::toMinor($invoice->total) <= 0) {
                throw ValidationException::withMessages(['invoice' => 'Add at least one line with an amount before issuing.']);
            }

            $today = CarbonImmutable::today(TenantContext::timezone());
            $number = $this->numbering->next($invoice->organization_id, $profile->invoicePrefix, $this->numbering->period($today, $profile->taxMode));
            $workspace = $invoice->workspace;

            $invoice->forceFill([
                'number' => $number,
                'status' => InvoiceStatus::Issued,
                'issue_date' => $today->toDateString(),
                'due_date' => $today->addDays(max(0, min(365, $dueInDays)))->toDateString(),
                'seller' => [...$profile->snapshot(), 'tax_label' => $profile->taxLabel],
                'buyer' => [
                    'name' => $workspace?->legal_name ?: $workspace?->name,
                    'address' => $workspace?->billing_address,
                    'tax_id' => $workspace?->tax_id,
                    'state_code' => $invoice->place_of_supply,
                    'state' => GstStates::name($invoice->place_of_supply),
                ],
                'issued_at' => now(),
                'issued_by_user_id' => $actor?->getKey(),
            ])->save();

            $this->audit->log('invoice.issued', "Issued invoice {$number} to {$workspace?->name} for {$invoice->currency} {$invoice->total}", $invoice, [
                'number' => $number,
                'currency' => $invoice->currency,
                'total' => $invoice->total,
            ], $actor);

            return $invoice;
        }, attempts: 3);
    }

    public function recordPayment(Invoice $issued, mixed $amount, CarbonImmutable $receivedOn, PaymentMethod $method, ?string $reference = null, ?string $notes = null, ?User $actor = null): InvoicePayment
    {
        try {
            $minor = InvoiceCalculator::hundredths($amount);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['amount' => 'Enter the amount received.']);
        }

        return DB::transaction(function () use ($issued, $minor, $receivedOn, $method, $reference, $notes, $actor): InvoicePayment {
            $invoice = Invoice::query()->whereKey($issued->getKey())->lockForUpdate()->firstOrFail();

            if ($invoice->status !== InvoiceStatus::Issued) {
                throw ValidationException::withMessages(['amount' => 'Payments are recorded only against an issued invoice that is not fully paid.']);
            }

            if ($minor <= 0 || $minor > $invoice->balanceMinor()) {
                throw ValidationException::withMessages(['amount' => 'Enter an amount above zero and no more than the balance of '.$invoice->currency.' '.self::decimal($invoice->balanceMinor()).'.']);
            }

            $day = $receivedOn->toDateString();

            if ($day > CarbonImmutable::today(TenantContext::timezone())->toDateString() || $day < $invoice->issue_date->toDateString()) {
                throw ValidationException::withMessages(['received_on' => 'The payment date must be between the issue date and today.']);
            }

            $payment = $invoice->payments()->create([
                'amount' => self::decimal($minor),
                'received_on' => $day,
                'method' => $method,
                'reference' => filled($reference) ? mb_substr(trim($reference), 0, 100) : null,
                'notes' => filled($notes) ? mb_substr(trim($notes), 0, 500) : null,
                'recorded_by_user_id' => $actor?->getKey(),
            ]);
            $paid = Invoice::toMinor($invoice->amount_paid) + $minor;

            $invoice->forceFill([
                'amount_paid' => self::decimal($paid),
                'status' => $paid + Invoice::toMinor($invoice->amount_credited) >= Invoice::toMinor($invoice->total) ? InvoiceStatus::Paid : InvoiceStatus::Issued,
            ])->save();

            return $payment;
        });
    }

    /**
     * Takes back a payment recorded by mistake. The invoice is open again
     * unless credit notes cover what is left.
     */
    public function removePayment(InvoicePayment $payment): Invoice
    {
        return DB::transaction(function () use ($payment): Invoice {
            $invoice = Invoice::query()->whereKey($payment->invoice_id)->lockForUpdate()->firstOrFail();
            $payment = InvoicePayment::query()->whereKey($payment->getKey())->where('invoice_id', $invoice->getKey())->firstOrFail();
            $paid = max(0, Invoice::toMinor($invoice->amount_paid) - Invoice::toMinor($payment->amount));

            $payment->delete();
            $invoice->forceFill([
                'amount_paid' => self::decimal($paid),
                'status' => $paid + Invoice::toMinor($invoice->amount_credited) >= Invoice::toMinor($invoice->total) ? InvoiceStatus::Paid : InvoiceStatus::Issued,
            ])->save();

            return $invoice;
        });
    }

    /**
     * Cancels an issued invoice nothing has been paid or credited against.
     * Its number stays used; a draft is deleted instead. The expenses and proposal
     * charges it billed are freed, to be billed again.
     */
    public function void(Invoice $issued, string $reason, ?User $actor = null): Invoice
    {
        return DB::transaction(function () use ($issued, $reason, $actor): Invoice {
            $invoice = Invoice::query()->whereKey($issued->getKey())->lockForUpdate()->firstOrFail();

            if ($invoice->status !== InvoiceStatus::Issued || Invoice::toMinor($invoice->amount_paid) > 0) {
                throw ValidationException::withMessages(['reason' => 'Only an issued invoice with no payments recorded can be voided.']);
            }

            if (Invoice::toMinor($invoice->amount_credited) > 0) {
                throw ValidationException::withMessages(['reason' => 'This invoice has credit notes. Issue a credit note for the rest instead of voiding it.']);
            }

            $invoice->forceFill([
                'status' => InvoiceStatus::Void,
                'voided_at' => now(),
                'void_reason' => mb_substr(trim($reason), 0, 500),
            ])->save();

            $lineIds = $invoice->lines()->pluck('id');
            Expense::query()->whereIn('invoice_line_id', $lineIds)->update(['invoice_line_id' => null]);
            ProposalLine::query()->whereIn('invoice_line_id', $lineIds)->update(['invoice_line_id' => null]);

            $this->audit->log('invoice.voided', "Voided invoice {$invoice->number}", $invoice, ['reason' => $invoice->void_reason], $actor);

            return $invoice;
        });
    }

    /**
     * Emails an issued invoice to the client's portal users and to any
     * other addresses given.
     *
     * @param  list<string>  $otherAddresses
     * @return int the recipients
     */
    public function send(Invoice $invoice, array $otherAddresses = [], ?User $actor = null): int
    {
        if (! in_array($invoice->status, [InvoiceStatus::Issued, InvoiceStatus::Paid], true)) {
            throw ValidationException::withMessages(['addresses' => 'Only an issued invoice can be sent.']);
        }

        $users = $this->clientUsers($invoice);
        $addresses = collect($otherAddresses)
            ->map(fn (string $address): string => mb_strtolower(trim($address)))
            ->filter(fn (string $address): bool => filter_var($address, FILTER_VALIDATE_EMAIL) !== false)
            ->reject(fn (string $address): bool => $users->contains(fn (User $user): bool => mb_strtolower((string) $user->email) === $address))
            ->unique()
            ->values();

        if ($users->isEmpty() && $addresses->isEmpty()) {
            throw ValidationException::withMessages(['addresses' => 'Nobody to send to: the client has no portal users. Add an email address.']);
        }

        $url = route('filament.admin.resources.invoices.view', ['tenant' => TenantContext::organization()?->slug, 'record' => $invoice->getKey()]);
        Notification::send($users, new InvoiceNotification($invoice, $url));

        foreach ($addresses as $address) {
            Notification::route('mail', $address)->notify(new InvoiceNotification($invoice, null));
        }

        $count = $users->count() + $addresses->count();
        $invoice->forceFill(['sent_at' => now()])->save();
        $this->audit->log('invoice.sent', "Sent invoice {$invoice->number} to {$count} recipient(s)", $invoice, ['recipients' => $count], $actor);

        return $count;
    }

    /**
     * The client's active portal users who can see the invoice's client.
     *
     * @return Collection<int, User>
     */
    public function clientUsers(Invoice $invoice): Collection
    {
        return Membership::query()
            ->where('organization_id', $invoice->organization_id)
            ->where('role', UserRole::Client)
            ->where('is_active', true)
            ->whereHas('workspaces', fn ($query) => $query->whereKey($invoice->workspace_id))
            ->with('user')
            ->get()
            ->map(fn (Membership $membership): ?User => $membership->user)
            ->filter(fn (?User $user): bool => $user !== null && $user->is_active !== false && filled($user->email))
            ->values();
    }

    /**
     * Minor units as a decimal string.
     */
    public static function decimal(int $minor): string
    {
        return ($minor < 0 ? '-' : '').intdiv(abs($minor), 100).'.'.str_pad((string) (abs($minor) % 100), 2, '0', STR_PAD_LEFT);
    }

    private function profile(): BillingProfile
    {
        return BillingProfile::for(TenantContext::organization());
    }
}

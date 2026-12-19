<?php

namespace App\Services\Payments;

use App\Enums\AlertSeverity;
use App\Enums\Integration;
use App\Enums\PaymentMethod;
use App\Enums\SubscriptionPaymentPurpose;
use App\Enums\SubscriptionPaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Enums\SuspensionReason;
use App\Enums\TaxMode;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\PlanPrice;
use App\Models\Subscription;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Audit\AuditLogger;
use App\Services\Finance\BillingProfile;
use App\Services\Finance\Invoicing;
use App\Services\Monitoring\AlertManager;
use App\Services\Platform\SubscriptionManager;
use App\Services\Platform\WorkspaceManager;
use App\Support\Finance\Gstin;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Online payments after their page is opened: whether the money arrived,
 * what it changes, and its invoice.
 *
 * FLI asks the provider for the page's state, when the provider notifies
 * it, when the payer comes back and every few minutes, and settles the
 * answer once, under a lock on the payment. SubscriptionManager changes
 * the subscription. Money that cannot be applied is never dropped: the
 * payment needs attention and the platform is alerted.
 *
 * The invoice is made by the selling organization, for the customer as one
 * of its clients. If that fails the subscription still counts as paid, and
 * the invoice is tried again.
 */
class SubscriptionPayments
{
    public function __construct(
        private Container $container,
        private SubscriptionManager $subscriptions,
        private Invoicing $invoicing,
        private WorkspaceManager $workspaces,
        private AlertManager $alerts,
        private AuditLogger $audit,
    ) {}

    public function provider(): ?PaymentProvider
    {
        return $this->container->bound(PaymentProvider::class) ? $this->container->make(PaymentProvider::class) : null;
    }

    /**
     * The organization that sells FLI and invoices its customers.
     */
    public function seller(): ?Organization
    {
        return Organization::query()->where('slug', config('fynnhub.payments.seller') ?: config('fynnhub.default_organization.slug'))->first();
    }

    /**
     * Whether payments can be taken and invoiced.
     */
    public function isReady(): bool
    {
        return $this->missing() === [];
    }

    /**
     * What is missing before payments can be taken, for platform
     * administrators.
     *
     * @return list<string>
     */
    public function missing(): array
    {
        $provider = $this->provider();
        $seller = $this->seller();

        return [
            ...$provider === null ? ['a payment provider'] : [],
            ...$provider?->isConfigured() === false ? ['the payment provider\'s keys'] : [],
            ...$seller?->isActive() === true
                ? array_map(fn (string $detail): string => "{$detail} in {$seller->name}'s billing settings", BillingProfile::for($seller)->missing())
                : ['the organization that sells FLI'],
            ...PlanPrice::query()->doesntExist() ? ['a price for a plan'] : [],
        ];
    }

    /**
     * Ask the provider where an unpaid payment stands, and settle the
     * answer.
     *
     * @throws PaymentProviderException
     */
    public function check(SubscriptionPayment $payment): SubscriptionPayment
    {
        $provider = $this->provider();

        if (! $payment->status->awaitsPayment() || $payment->provider_checkout_id === null || $provider?->name() !== $payment->provider) {
            return $payment;
        }

        return $this->settle($payment, $provider->state($payment->provider_checkout_id));
    }

    /**
     * Close a page nobody has paid on. When the provider refuses, because
     * it was just paid, that payment is settled instead.
     *
     * @throws PaymentProviderException
     */
    public function close(SubscriptionPayment $payment): SubscriptionPayment
    {
        $provider = $this->provider();

        if ($payment->provider_checkout_id !== null && $provider?->name() === $payment->provider) {
            try {
                $provider->cancel($payment->provider_checkout_id);
            } catch (PaymentProviderException $exception) {
                $payment = $this->check($payment);

                return $payment->status === SubscriptionPaymentStatus::Open ? throw $exception : $payment;
            }
        }

        return $this->settle($payment, PaymentState::closed());
    }

    /**
     * Settle every payment that may have moved without FLI hearing of it,
     * and invoice what could not be invoiced before.
     *
     * @return array{settled: int, failed: int}
     */
    public function catchUp(): array
    {
        $settled = 0;
        $failed = 0;

        SubscriptionPayment::query()->where('status', SubscriptionPaymentStatus::Open)->eachById(function (SubscriptionPayment $payment) use (&$settled, &$failed): void {
            try {
                $settled += $this->check($payment)->status === SubscriptionPaymentStatus::Open ? 0 : 1;
            } catch (Throwable $exception) {
                report($exception);
                $failed++;
            }
        });

        SubscriptionPayment::query()->where('status', SubscriptionPaymentStatus::Paid)->whereNull('invoice_id')->eachById(function (SubscriptionPayment $payment) use (&$failed): void {
            $failed += $this->invoice($payment) === null ? 1 : 0;
        });

        return ['settled' => $settled, 'failed' => $failed];
    }

    /**
     * Apply a payment that needed attention, once what kept it has been put
     * right.
     */
    public function apply(SubscriptionPayment $payment, User $by): SubscriptionPayment
    {
        $payment = DB::transaction(function () use ($payment, $by): SubscriptionPayment {
            $payment = $this->lockedForAttention($payment);

            if (! $payment->arrivedInFull()) {
                $this->refuse('Another amount than asked for arrived. Settle this payment by hand.');
            }

            $this->change($payment, $by);
            $payment->save();

            return $payment;
        });

        $this->alerts(fn () => $this->alerts->resolve(self::attentionKey($payment), 'Applied.'));
        $this->invoice($payment);

        return $payment->refresh();
    }

    /**
     * The platform team settled a payment that needed attention: returned
     * the money, or changed the subscription and invoiced it by hand.
     */
    public function handled(SubscriptionPayment $payment, string $note, User $by): SubscriptionPayment
    {
        $payment = DB::transaction(function () use ($payment, $note, $by): SubscriptionPayment {
            $payment = $this->lockedForAttention($payment);
            $payment->update(['status' => SubscriptionPaymentStatus::Handled]);
            $this->log('subscription.payment_handled', "Payment {$payment->reference} settled by hand", $payment, ['note' => $note], $by);

            return $payment;
        });

        $this->alerts(fn () => $this->alerts->resolve(self::attentionKey($payment), $note));

        return $payment;
    }

    /**
     * Money was returned for a payment, `$refundedMinor` in all so far. The
     * subscription stays as it is: what a refund means for it is for the
     * platform team to decide.
     *
     * @return bool whether it is a payment of a subscription
     */
    public function refunded(string $provider, string $paymentId, int $refundedMinor): bool
    {
        $payment = SubscriptionPayment::query()->where('provider', $provider)->where('provider_payment_id', $paymentId)->first();

        if ($payment === null) {
            return false;
        }

        $changed = DB::transaction(function () use ($payment, $refundedMinor): ?SubscriptionPayment {
            $payment = SubscriptionPayment::query()->whereKey($payment->getKey())->lockForUpdate()->firstOrFail();

            // Notifications can come twice and out of order; the sum only grows.
            if ($refundedMinor <= Invoice::toMinor($payment->refunded_amount)) {
                return null;
            }

            $payment->update(['refunded_amount' => Invoicing::decimal($refundedMinor)]);
            $this->log('subscription.payment_refunded', "Refund recorded for payment {$payment->reference}", $payment, ['refunded' => $payment->refunded_amount, 'currency' => $payment->currency]);

            return $payment;
        });

        if ($changed !== null) {
            $invoice = $changed->invoice?->number;
            $this->alerts(fn () => $this->alerts->raise(
                'subscription_payment.refunded.'.$changed->getKey(),
                AlertSeverity::Warning,
                "Refund to {$changed->organization->name}",
                "{$changed->currency} {$changed->refunded_amount} of {$changed->currency} {$changed->amount} was returned. ".($invoice === null ? '' : "Issue a credit note for invoice {$invoice}. ").'The subscription has not changed; end or change it under Administration, All organizations, if needed.',
                Integration::Payments,
            ));
        }

        return true;
    }

    /**
     * Invoice a paid payment, once. Null when it could not be, which the
     * platform is alerted about.
     */
    public function invoice(SubscriptionPayment $payment): ?Invoice
    {
        try {
            $seller = $this->seller() ?? throw ValidationException::withMessages(['invoice' => 'The organization that sells FLI does not exist.']);
            $invoice = TenantContext::run($seller, fn (): Invoice => DB::transaction(fn (): Invoice => $this->makeInvoice($seller, $payment)));
        } catch (Throwable $exception) {
            if (! $exception instanceof ValidationException) {
                report($exception);
            }

            $this->alerts(fn () => $this->alerts->raise(
                self::invoiceKey($payment),
                AlertSeverity::Critical,
                "No invoice yet for {$payment->organization->name}'s payment",
                'The payment is applied. '.($exception instanceof ValidationException ? $exception->getMessage() : 'The invoice could not be made; the error is in the log.').' It is tried again every few minutes.',
                Integration::Payments,
            ));

            return null;
        }

        $this->alerts(fn () => $this->alerts->resolve(self::invoiceKey($payment), "Invoice {$invoice->number}."));

        return $invoice;
    }

    /**
     * What was bought, for the payment page and the invoice.
     */
    public static function describe(SubscriptionPayment $payment): string
    {
        return config('app.name').' '.$payment->plan->getLabel().' plan, '.mb_strtolower($payment->billing_interval->getLabel());
    }

    /**
     * Where a subscription is supplied: the state of the buyer's GSTIN, the
     * state it gave, or the seller's own.
     *
     * @param  array{tax_id: ?string, state_code: ?string}  $buyer
     */
    public static function placeOfSupply(BillingProfile $seller, array $buyer): ?string
    {
        return $seller->taxMode === TaxMode::Gst ? Gstin::stateCode($buyer['tax_id']) ?? $buyer['state_code'] ?? $seller->stateCode : null;
    }

    /**
     * Record what the provider said about the page, once. A payment that
     * arrived changes the subscription in the same transaction, so both
     * happen or neither does.
     */
    private function settle(SubscriptionPayment $payment, PaymentState $state): SubscriptionPayment
    {
        $payment = DB::transaction(function () use ($payment, $state): SubscriptionPayment {
            $payment = SubscriptionPayment::query()->whereKey($payment->getKey())->lockForUpdate()->firstOrFail();

            if (! $payment->status->awaitsPayment() || (! $state->isPaid && ! $state->isClosed)) {
                return $payment;
            }

            if ($state->isClosed) {
                $payment->update(['status' => SubscriptionPaymentStatus::Closed]);

                return $payment;
            }

            $payment->fill([
                'provider_payment_id' => $state->paymentId,
                'method' => $state->method === null ? null : mb_substr($state->method, 0, 30),
                'paid_at' => $state->paidAt ?? now(),
                'received_amount' => $state->currency === $payment->currency ? Invoicing::decimal($state->amountMinor) : null,
            ]);

            try {
                if (! $payment->arrivedInFull()) {
                    $this->refuse("{$state->currency} ".Invoicing::decimal($state->amountMinor)." arrived instead of {$payment->currency} {$payment->amount}.");
                }

                // Inside a transaction of its own: a refusal undoes all of it.
                DB::transaction(fn () => $this->change($payment));
            } catch (ValidationException $exception) {
                $payment->fill(['status' => SubscriptionPaymentStatus::Attention, 'problem' => mb_substr($exception->getMessage(), 0, 500)]);
            }

            $payment->save();

            return $payment;
        });

        if (! $payment->wasChanged('provider_payment_id')) {
            return $payment;
        }

        if ($payment->status === SubscriptionPaymentStatus::Attention) {
            $this->alerts(fn () => $this->alerts->raise(
                self::attentionKey($payment),
                AlertSeverity::Critical,
                "{$payment->organization->name} paid, but its subscription has not changed",
                "{$payment->currency} {$payment->amount} for the {$payment->plan->getLabel()} plan, payment {$payment->reference}. {$payment->problem} Settle it under Administration, Subscription payments.",
                Integration::Payments,
            ));

            return $payment;
        }

        $this->invoice($payment);

        return $payment->refresh();
    }

    /**
     * What the payment does to the subscription. Refused, with the reason,
     * when the subscription is no longer what was paid for.
     */
    private function change(SubscriptionPayment $payment, ?User $by = null): void
    {
        $organization = $payment->organization()->firstOrFail();
        $subscription = $this->subscriptions->for($organization);

        if ($organization->suspension_reason === SuspensionReason::Platform) {
            $this->refuse('The platform has suspended this organization.');
        }

        if ($subscription->isManaged()) {
            $this->refuse('The platform manages this subscription, which has no end.');
        }

        // Whoever pays for the next period no longer wants it to end.
        if ($subscription->cancel_at_period_end) {
            $this->subscriptions->resume($organization, $by);
        }

        $subscription = match (true) {
            $payment->purpose === SubscriptionPaymentPurpose::Upgrade => $this->upgrade($payment, $organization, $subscription, $by),
            ! $this->subscriptions->isRenewable($subscription) => $this->subscriptions->activate($organization, $payment->plan, $payment->billing_interval, $by),
            $payment->purpose === SubscriptionPaymentPurpose::Start && $organization->plan !== $payment->plan => $this->refuse("The organization is on the {$organization->plan->getLabel()} plan by now."),
            default => $this->subscriptions->renew($organization, $by, $payment->plan, $payment->billing_interval),
        };

        $payment->fill(['status' => SubscriptionPaymentStatus::Paid, 'problem' => null, 'period_start' => $subscription->current_period_start, 'period_end' => $subscription->current_period_end]);
        $organization->refresh();

        $this->log('subscription.paid', "{$payment->currency} {$payment->amount} received for the {$payment->plan->getLabel()} plan", $payment, ['method' => $payment->method], $by);
        $this->subscriptions->tellOwners($organization, 'Your payment has arrived', "The {$payment->plan->getLabel()} plan is paid until ".$payment->period_end->setTimezone($organization->timezone)->format('d M Y').'. The invoice is on your Subscription page.');
    }

    /**
     * A larger plan takes the place of the paid period its price was
     * reduced for. What was bought before ends here, so it is not credited
     * again.
     */
    private function upgrade(SubscriptionPayment $payment, Organization $organization, Subscription $subscription, ?User $by): Subscription
    {
        $isAsQuoted = in_array($subscription->status, [SubscriptionStatus::Active, SubscriptionStatus::PastDue], true)
            && $payment->replaces_until !== null
            && $subscription->current_period_end?->equalTo($payment->replaces_until) === true
            && $organization->plan->isSmallerThan($payment->plan);

        if (! $isAsQuoted) {
            $this->refuse('The subscription changed after this larger plan was priced.');
        }

        $subscription = $this->subscriptions->activate($organization, $payment->plan, $payment->billing_interval, $by);
        $from = $subscription->current_period_start;

        SubscriptionPayment::query()->where('organization_id', $organization->getKey())->where('period_start', '>', $from)->update(['period_start' => $from]);
        SubscriptionPayment::query()->where('organization_id', $organization->getKey())->where('period_end', '>', $from)->update(['period_end' => $from]);

        return $subscription;
    }

    private function makeInvoice(Organization $seller, SubscriptionPayment $payment): Invoice
    {
        $payment = SubscriptionPayment::query()->whereKey($payment->getKey())->lockForUpdate()->firstOrFail();

        if ($payment->invoice !== null) {
            return $payment->invoice;
        }

        if ($payment->status !== SubscriptionPaymentStatus::Paid) {
            $this->refuse('Only a paid payment is invoiced.');
        }

        $profile = BillingProfile::for($seller);
        $credit = Invoice::toMinor($payment->credit);
        $days = fn (CarbonImmutable $moment): string => $moment->setTimezone($seller->timezone)->format('d M Y');

        $invoice = $this->invoicing->draft($this->clientFor($seller, $payment), [[
            'description' => self::describe($payment).', '.$days($payment->period_start).' to '.$days($payment->period_end).($credit === 0 ? '' : ", less {$payment->currency} {$payment->credit} for the unused part of the previous plan"),
            'unit_price' => Invoicing::decimal(Invoice::toMinor($payment->price) - $credit),
        ]], currency: $payment->currency);

        $invoice->forceFill(['place_of_supply' => self::placeOfSupply($profile, $payment->buyer), 'notes' => "Paid online, reference {$payment->provider_payment_id}."])->save();
        $invoice = $this->invoicing->issue($invoice, 0);

        if (Invoice::toMinor($invoice->total) !== Invoice::toMinor($payment->amount)) {
            $this->refuse("With {$seller->name}'s billing settings as they are now the invoice would come to {$invoice->total}, not the {$payment->amount} that was paid.");
        }

        $this->invoicing->recordPayment($invoice, $invoice->total, CarbonImmutable::today($seller->timezone), self::paymentMethod($payment->method), $payment->provider_payment_id);
        $payment->update(['invoice_id' => $invoice->getKey()]);

        return $invoice->refresh();
    }

    /**
     * The customer as a client of the selling organization, with the
     * invoice details it gave for this payment.
     */
    private function clientFor(Organization $seller, SubscriptionPayment $payment): Workspace
    {
        $subscription = Subscription::query()->where('organization_id', $payment->organization_id)->lockForUpdate()->firstOrFail();
        $workspace = Workspace::query()->find($subscription->billing_workspace_id) ?? $this->workspaces->create($seller, [
            'name' => $payment->organization->name,
            'notes' => 'Subscribes to '.config('app.name').'. Added at its first online payment; its invoice details come from its own payment form.',
        ]);

        $workspace->update(['legal_name' => $payment->buyer['name'], 'billing_address' => $payment->buyer['address'], 'tax_id' => $payment->buyer['tax_id']]);
        $subscription->update(['billing_workspace_id' => $workspace->getKey()]);

        return $workspace;
    }

    private function lockedForAttention(SubscriptionPayment $payment): SubscriptionPayment
    {
        $payment = SubscriptionPayment::query()->whereKey($payment->getKey())->lockForUpdate()->firstOrFail();

        return $payment->status === SubscriptionPaymentStatus::Attention ? $payment : $this->refuse('This payment does not need attention any more.');
    }

    /**
     * Razorpay's names for how it was paid, as invoices record it.
     */
    private static function paymentMethod(?string $method): PaymentMethod
    {
        return match ($method) {
            'card', 'emi' => PaymentMethod::Card,
            'upi' => PaymentMethod::Upi,
            'netbanking', 'bank_transfer' => PaymentMethod::BankTransfer,
            default => PaymentMethod::Other,
        };
    }

    /**
     * An entry in the customer's own audit trail.
     *
     * @param  array<string, mixed>  $details
     */
    private function log(string $action, string $description, SubscriptionPayment $payment, array $details = [], ?User $by = null): void
    {
        TenantContext::run($payment->organization_id, fn () => $this->audit->log($action, $description, $payment->organization, ['organization_id' => $payment->organization_id, 'reference' => $payment->reference, ...$details], $by));
    }

    /**
     * Alerts about payments are the platform's, not the customer's.
     */
    private function alerts(callable $change): void
    {
        TenantContext::run(null, fn () => $change());
    }

    private static function attentionKey(SubscriptionPayment $payment): string
    {
        return 'subscription_payment.attention.'.$payment->getKey();
    }

    private static function invoiceKey(SubscriptionPayment $payment): string
    {
        return 'subscription_payment.invoice.'.$payment->getKey();
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['payment' => $message]);
    }
}

<?php

namespace App\Services\Payments;

use App\Enums\BillingInterval;
use App\Enums\Plan;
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
use App\Services\Audit\AuditLogger;
use App\Services\Finance\BillingProfile;
use App\Services\Finance\InvoiceCalculator;
use App\Services\Finance\Invoicing;
use App\Services\Platform\Entitlements;
use App\Services\Platform\SubscriptionManager;
use App\Support\Finance\Gstin;
use App\Support\Finance\GstStates;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;

/**
 * What an organization can pay for online, and opening the page to pay on.
 *
 * The next period follows the last one. A larger plan starts at once, and
 * what is left of the periods paid online is taken off its price; a period
 * recorded by hand has no known price, so the platform team changes that
 * plan. A smaller plan is planned for the renewal instead. An organization
 * has one open page at a time: opening another closes it.
 */
class SubscriptionCheckout
{
    /**
     * The smallest charge before tax, in minor units.
     */
    private const int LeastCharge = 100;

    public function __construct(
        private SubscriptionManager $subscriptions,
        private SubscriptionPayments $payments,
        private Entitlements $entitlements,
        private InvoiceCalculator $calculator,
        private AuditLogger $audit,
    ) {}

    /**
     * Why the organization cannot pay online, for its owner; null when it
     * can.
     */
    public function refusal(Organization $organization): ?string
    {
        $subscription = $this->subscriptions->for($organization);

        return match (true) {
            ! $this->payments->isReady() => 'Online payment is not available. Ask the platform team.',
            $organization->is($this->payments->seller()) => 'This organization sells FLI; it does not pay for it.',
            $organization->suspension_reason === SuspensionReason::Platform => 'The platform has suspended this organization. Contact the platform team.',
            $subscription->isManaged() => 'The platform manages this subscription. Ask the platform team to change it.',
            $subscription->cancel_at_period_end => 'This subscription is set to end. Keep it on the Subscription page before you pay for more.',
            default => null,
        };
    }

    /**
     * A link to the payment page choice, for owners' emails and the panel;
     * null when there is nothing to pay for online.
     */
    public function payUrl(Organization $organization): ?string
    {
        $organization->refresh();

        return $this->offers($organization) === []
            ? null
            : URL::temporarySignedRoute('subscription.pay', now()->addDays(60), ['organization' => $organization->getKey()]);
    }

    /**
     * The plans that can be paid for now, from the smallest to the largest.
     *
     * @param  array{name: string, address: ?string, tax_id: ?string, state_code: ?string}|null  $buyer
     * @return list<PlanOffer>
     */
    public function offers(Organization $organization, ?array $buyer = null): array
    {
        if ($this->refusal($organization) !== null) {
            return [];
        }

        $subscription = $this->subscriptions->for($organization);
        $buyer ??= $this->buyer($organization);

        return PlanPrice::query()->get()
            ->sortBy(fn (PlanPrice $price): array => [array_search($price->plan, Plan::cases(), true), array_search($price->billing_interval, BillingInterval::cases(), true)])
            ->map(fn (PlanPrice $price): ?PlanOffer => $this->offer($organization, $subscription, $price, $buyer))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Open a page to pay on and keep who is invoiced.
     *
     * @param  array<string, mixed>  $buyer
     */
    public function start(Organization $organization, Plan $plan, BillingInterval $interval, array $buyer, ?User $by = null): SubscriptionPayment
    {
        $buyer = $this->checkedBuyer($buyer);

        try {
            return Cache::lock('subscription-checkout:'.$organization->getKey(), 120)->block(10, function () use ($organization, $plan, $interval, $buyer, $by): SubscriptionPayment {
                $this->closeEarlierPages($organization);

                return $this->open($organization->refresh(), $plan, $interval, $buyer, $by);
            });
        } catch (LockTimeoutException) {
            $this->refuse('A payment page is already being opened. Try again in a moment.');
        }
    }

    /**
     * Who is invoiced: what was entered at the last payment, else the
     * organization's own billing settings.
     *
     * @return array{name: string, address: ?string, tax_id: ?string, state_code: ?string}
     */
    public function buyer(Organization $organization): array
    {
        $saved = (array) ($organization->settings['subscription_buyer'] ?? []);
        $profile = BillingProfile::for($organization);

        return [
            'name' => (string) ($saved['name'] ?? $profile->legalName),
            'address' => $saved === [] ? $profile->address : ($saved['address'] ?? null),
            'tax_id' => $saved === [] ? $profile->taxId : ($saved['tax_id'] ?? null),
            'state_code' => $saved === [] ? $profile->stateCode : GstStates::code($saved['state_code'] ?? null),
        ];
    }

    /**
     * @param  array{name: string, address: ?string, tax_id: ?string, state_code: ?string}  $buyer
     */
    private function offer(Organization $organization, Subscription $subscription, PlanPrice $price, array $buyer): ?PlanOffer
    {
        $purpose = $this->purpose($organization, $subscription, $price->plan);
        $credit = $purpose === SubscriptionPaymentPurpose::Upgrade ? $this->creditFor($subscription, $price->currency) : 0;

        if ($purpose === null || $credit === null) {
            return null;
        }

        $amount = Invoice::toMinor($price->amount);
        $problems = $this->entitlements->problemsWith($organization, $price->plan);

        if ($amount - $credit < self::LeastCharge) {
            $problems[] = 'What is left of your paid period is worth more than this. Choose the yearly price, or wait for the renewal.';
            $credit = 0;
        }

        return new PlanOffer(
            $price->plan,
            $price->billing_interval,
            $purpose,
            $price->currency,
            $amount,
            $credit,
            $this->taxOn($amount - $credit, $buyer),
            $problems,
            $purpose === SubscriptionPaymentPurpose::Upgrade ? $subscription->current_period_end : null,
        );
    }

    /**
     * What paying for the plan now would do, or null when it is not sold
     * now. The next period is sold once the current one has begun, so at
     * most one is paid ahead.
     */
    private function purpose(Organization $organization, Subscription $subscription, Plan $plan): ?SubscriptionPaymentPurpose
    {
        return match (true) {
            ! $this->subscriptions->isRenewable($subscription) => SubscriptionPaymentPurpose::Start,
            $subscription->status !== SubscriptionStatus::Active => SubscriptionPaymentPurpose::Renewal,
            $organization->plan->isSmallerThan($plan) => SubscriptionPaymentPurpose::Upgrade,
            $plan === ($subscription->next_plan ?? $organization->plan) && $subscription->current_period_start?->lte(now()) === true => SubscriptionPaymentPurpose::Renewal,
            default => null,
        };
    }

    /**
     * What the rest of the paid time is worth at the prices it was bought
     * for, or null when online payments do not account for all of it.
     */
    private function creditFor(Subscription $subscription, string $currency): ?int
    {
        $now = CarbonImmutable::now()->startOfSecond();
        $accountedFor = 0;
        $credit = 0;

        SubscriptionPayment::query()
            ->where('organization_id', $subscription->organization_id)
            ->where('status', SubscriptionPaymentStatus::Paid)
            ->where('currency', $currency)
            ->where('refunded_amount', 0)
            ->where('period_end', '>', $now)
            ->get()
            ->each(function (SubscriptionPayment $payment) use ($now, &$accountedFor, &$credit): void {
                $left = $payment->period_end->getTimestamp() - max($now->getTimestamp(), $payment->period_start->getTimestamp());
                $accountedFor += $left;
                $credit += intdiv(Invoice::toMinor($payment->price) * $left, $payment->period_end->getTimestamp() - $payment->period_start->getTimestamp());
            });

        return $accountedFor === $subscription->current_period_end->getTimestamp() - $now->getTimestamp() ? $credit : null;
    }

    /**
     * @param  array{name: string, address: ?string, tax_id: ?string, state_code: ?string}  $buyer
     */
    private function taxOn(int $net, array $buyer): int
    {
        $profile = BillingProfile::for($this->payments->seller());

        return $this->calculator->calculate($profile->taxMode, $profile->stateCode, SubscriptionPayments::placeOfSupply($profile, $buyer), $profile->taxLabel, [
            ['quantity' => 1, 'unit_price' => Invoicing::decimal($net), 'tax_rate' => $profile->defaultTaxRate],
        ])['tax'];
    }

    /**
     * Two open pages could both be paid, so an earlier one is closed at the
     * provider first. If it was paid meanwhile, that counts instead.
     */
    private function closeEarlierPages(Organization $organization): void
    {
        $open = SubscriptionPayment::query()->where('organization_id', $organization->getKey())->where('status', SubscriptionPaymentStatus::Open)->get();

        foreach ($open as $payment) {
            try {
                $payment = $this->payments->close($payment);
            } catch (PaymentProviderException $exception) {
                report($exception);
                $this->refuse('The payment service does not answer. Try again in a few minutes.');
            }

            if ($payment->status !== SubscriptionPaymentStatus::Closed) {
                $this->refuse('Your earlier payment has arrived. Look at your subscription before you pay again.');
            }
        }
    }

    /**
     * @param  array{name: string, address: string, tax_id: ?string, state_code: ?string}  $buyer
     */
    private function open(Organization $organization, Plan $plan, BillingInterval $interval, array $buyer, ?User $by): SubscriptionPayment
    {
        $refusal = $this->refusal($organization);

        if ($refusal !== null) {
            $this->refuse($refusal);
        }

        $offer = collect($this->offers($organization, $buyer))->first(fn (PlanOffer $offer): bool => $offer->plan === $plan && $offer->interval === $interval);

        if ($offer === null) {
            $this->refuse('This plan cannot be paid for online now. Choose another one, or ask the platform team.');
        }

        if ($offer->problems !== []) {
            $this->refuse("The {$plan->getLabel()} plan cannot be taken now. ".implode(' ', $offer->problems));
        }

        $organization->forceFill(['settings' => [...$organization->settings ?? [], 'subscription_buyer' => $buyer]])->save();
        $provider = $this->payments->provider();
        $expiresAt = CarbonImmutable::now()->addMinutes(max(20, (int) config('fynnhub.payments.page_minutes')));

        $payment = SubscriptionPayment::query()->create([
            'organization_id' => $organization->getKey(),
            'purpose' => $offer->purpose,
            'plan' => $plan,
            'billing_interval' => $interval,
            'currency' => $offer->currency,
            'price' => Invoicing::decimal($offer->price),
            'credit' => Invoicing::decimal($offer->credit),
            'tax' => Invoicing::decimal($offer->tax),
            'amount' => Invoicing::decimal($offer->total()),
            'buyer' => $buyer,
            'replaces_until' => $offer->replacesUntil,
            'status' => SubscriptionPaymentStatus::Open,
            'provider' => $provider->name(),
            'expires_at' => $expiresAt,
            'created_by_user_id' => $by?->getKey(),
        ]);

        try {
            $page = $provider->open(new PaymentRequest(
                reference: $payment->reference,
                amountMinor: $offer->total(),
                currency: $offer->currency,
                description: SubscriptionPayments::describe($payment),
                returnUrl: route('subscription.payment', ['reference' => $payment->reference]),
                expiresAt: $expiresAt,
            ));
        } catch (PaymentProviderException $exception) {
            report($exception);
            $payment->update(['status' => SubscriptionPaymentStatus::Closed, 'problem' => mb_substr($exception->getMessage(), 0, 500)]);
            $this->refuse('The payment page could not be opened. Try again in a few minutes.');
        }

        $payment->update(['provider_checkout_id' => $page->id, 'checkout_url' => $page->url]);
        $this->audit->log('subscription.payment_opened', "Payment page opened: {$plan->getLabel()} plan, ".mb_strtolower($interval->getLabel()), $organization, [
            'organization_id' => $organization->getKey(),
            'reference' => $payment->reference,
            'purpose' => $offer->purpose->value,
            'currency' => $offer->currency,
            'amount' => $payment->amount,
        ], $by);

        return $payment;
    }

    /**
     * @param  array<string, mixed>  $buyer
     * @return array{name: string, address: string, tax_id: ?string, state_code: ?string}
     */
    private function checkedBuyer(array $buyer): array
    {
        $text = fn (string $key, int $length): ?string => is_string($buyer[$key] ?? null) && trim($buyer[$key]) !== '' ? mb_substr(trim($buyer[$key]), 0, $length) : null;
        $name = $text('name', 200);
        $address = $text('address', 1000);
        $taxId = $text('tax_id', 30);
        $state = GstStates::code($buyer['state_code'] ?? null);

        if ($name === null || $address === null) {
            throw ValidationException::withMessages([$name === null ? 'name' : 'address' => 'Enter the name and address for the invoice.']);
        }

        if (BillingProfile::for($this->payments->seller())->taxMode === TaxMode::Gst) {
            if ($state === null) {
                throw ValidationException::withMessages(['state_code' => 'Choose your state.']);
            }

            if ($taxId !== null && $state !== GstStates::OutsideIndia) {
                $taxId = Gstin::normalise($taxId);

                if (! Gstin::isValid($taxId)) {
                    throw ValidationException::withMessages(['tax_id' => 'Enter a valid 15-character GSTIN, or leave it empty.']);
                }

                if (Gstin::stateCode($taxId) !== $state) {
                    throw ValidationException::withMessages(['state_code' => 'Your GSTIN is registered in '.GstStates::name(Gstin::stateCode($taxId)).'.']);
                }
            }
        }

        return ['name' => $name, 'address' => $address, 'tax_id' => $taxId, 'state_code' => $state];
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['plan' => $message]);
    }
}

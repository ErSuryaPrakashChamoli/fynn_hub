<?php

namespace App\Services\Payments;

use Illuminate\Http\Request;

/**
 * A service that takes payments for FLI subscriptions on a page of its
 * own, so card and bank details never reach FLI. None is configured until
 * the owner chooses one (O-04); platform administrators then record
 * payments by hand.
 *
 * FLI believes only what the provider answers when asked for a payment
 * page's state. Its notifications say when to ask.
 */
interface PaymentProvider
{
    /**
     * What its payments are recorded under.
     */
    public function name(): string;

    /**
     * Whether its credentials are set.
     */
    public function isConfigured(): bool;

    /**
     * Opens a page where the amount can be paid once, in full.
     *
     * @throws PaymentProviderException
     */
    public function open(PaymentRequest $request): PaymentPage;

    /**
     * Where the page with this ID stands now.
     *
     * @throws PaymentProviderException
     */
    public function state(string $checkoutId): PaymentState;

    /**
     * Closes a page nobody has paid on. Refused when it was just paid.
     *
     * @throws PaymentProviderException
     */
    public function cancel(string $checkoutId): void;

    /**
     * Whether the provider signed this notification.
     */
    public function hasSigned(Request $request): bool;

    /**
     * What a signed notification is about.
     */
    public function event(Request $request): PaymentEvent;
}

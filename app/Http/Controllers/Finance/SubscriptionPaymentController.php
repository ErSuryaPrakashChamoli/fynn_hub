<?php

namespace App\Http\Controllers\Finance;

use App\Enums\BillingInterval;
use App\Enums\Plan;
use App\Enums\TaxMode;
use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\SubscriptionPayment;
use App\Services\Finance\BillingProfile;
use App\Services\Finance\InvoiceDocument;
use App\Services\Payments\PaymentProviderException;
use App\Services\Payments\SubscriptionCheckout;
use App\Services\Payments\SubscriptionPayments;
use App\Support\Finance\GstStates;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Paying for a subscription. The link to choose a plan is signed for one
 * organization and works without signing in, so the owners of a suspended
 * one can still pay. The payment itself is made on the provider's page.
 */
class SubscriptionPaymentController extends Controller
{
    public function choose(int $organization, SubscriptionCheckout $checkout, SubscriptionPayments $payments): View
    {
        $customer = Organization::query()->findOrFail($organization);

        return view('finance.subscription-pay', [
            'customer' => $customer,
            'refusal' => $checkout->refusal($customer),
            'offers' => $checkout->offers($customer),
            'buyer' => $checkout->buyer($customer),
            'states' => BillingProfile::for($payments->seller())->taxMode === TaxMode::Gst ? GstStates::options() : [],
        ]);
    }

    public function start(Request $request, int $organization, SubscriptionCheckout $checkout): RedirectResponse
    {
        $customer = Organization::query()->findOrFail($organization);
        $data = $request->validate([
            'plan' => ['required', 'string', 'regex:/^[a-z]+:[a-z]+$/'],
            'name' => ['required', 'string', 'max:200'],
            'address' => ['required', 'string', 'max:1000'],
            'tax_id' => ['nullable', 'string', 'max:30'],
            'state_code' => ['nullable', 'string'],
        ], ['plan.*' => 'Choose a plan.']);

        [$plan, $interval] = explode(':', $data['plan']);

        try {
            $payment = $checkout->start(
                $customer,
                Plan::tryFrom($plan) ?? throw ValidationException::withMessages(['plan' => 'Choose a plan.']),
                BillingInterval::tryFrom($interval) ?? throw ValidationException::withMessages(['plan' => 'Choose a plan.']),
                $data,
                $request->user(),
            );
        } catch (ValidationException $exception) {
            return redirect()->to($request->fullUrl())->withErrors($exception->errors())->withInput();
        }

        return redirect()->away($payment->checkout_url);
    }

    /**
     * Where the payer comes back to. What the address says about the
     * payment is not believed; the provider is asked.
     */
    public function show(string $reference, SubscriptionPayments $payments): View
    {
        $payment = $this->payment($reference);

        try {
            $payment = $payments->check($payment);
        } catch (PaymentProviderException $exception) {
            report($exception);
        }

        return view('finance.subscription-payment', ['payment' => $payment]);
    }

    public function invoice(string $reference, SubscriptionPayments $payments, InvoiceDocument $documents): View
    {
        $invoice = $this->payment($reference)->invoice;

        abort_if($invoice === null, 404);

        return TenantContext::run($payments->seller(), fn (): View => view('finance.subscription-invoice', ['document' => $documents->data($invoice)]));
    }

    private function payment(string $reference): SubscriptionPayment
    {
        return SubscriptionPayment::query()->where('reference', $reference)->with('organization')->firstOrFail();
    }
}

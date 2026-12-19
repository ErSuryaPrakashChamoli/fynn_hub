<?php

namespace App\Models;

use App\Enums\BillingInterval;
use App\Enums\Plan;
use App\Enums\SubscriptionPaymentPurpose;
use App\Enums\SubscriptionPaymentStatus;
use Database\Factories\SubscriptionPaymentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An online payment for an organization's subscription. `price` less
 * `credit` is what is charged before tax, `amount` with it. `buyer` is who
 * is invoiced: {name, address, tax_id, state_code}. `replaces_until` is
 * the end of the paid period a larger plan takes the place of. The period
 * is the one the payment bought, cut short when a larger plan replaces it.
 *
 * Opened by App\Services\Payments\SubscriptionCheckout and settled by
 * App\Services\Payments\SubscriptionPayments. Not tenant-scoped on
 * purpose, like subscriptions: tenant screens read only their own.
 */
#[Fillable([
    'organization_id', 'purpose', 'plan', 'billing_interval', 'currency', 'price', 'credit', 'tax', 'amount', 'buyer', 'replaces_until',
    'status', 'problem', 'provider', 'provider_checkout_id', 'checkout_url', 'expires_at', 'provider_payment_id', 'method',
    'received_amount', 'refunded_amount', 'paid_at', 'period_start', 'period_end', 'invoice_id', 'created_by_user_id',
])]
class SubscriptionPayment extends Model
{
    /** @use HasFactory<SubscriptionPaymentFactory> */
    use HasFactory, HasUlids;

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['reference'];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'purpose' => SubscriptionPaymentPurpose::class,
            'plan' => Plan::class,
            'billing_interval' => BillingInterval::class,
            'price' => 'decimal:2',
            'credit' => 'decimal:2',
            'tax' => 'decimal:2',
            'amount' => 'decimal:2',
            'buyer' => 'array',
            'replaces_until' => 'immutable_datetime',
            'status' => SubscriptionPaymentStatus::class,
            'expires_at' => 'immutable_datetime',
            'received_amount' => 'decimal:2',
            'refunded_amount' => 'decimal:2',
            'paid_at' => 'immutable_datetime',
            'period_start' => 'immutable_datetime',
            'period_end' => 'immutable_datetime',
        ];
    }

    /**
     * Whether exactly what was asked for arrived, in its currency.
     */
    public function arrivedInFull(): bool
    {
        return $this->received_amount !== null && Invoice::toMinor($this->received_amount) === Invoice::toMinor($this->amount);
    }

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * The invoice belongs to the selling organization.
     *
     * @return BelongsTo<Invoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class)->withoutGlobalScopes();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}

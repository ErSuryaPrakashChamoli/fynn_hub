<?php

namespace App\Models;

use App\Enums\BillingInterval;
use App\Enums\Plan;
use App\Enums\SubscriptionStatus;
use Database\Factories\SubscriptionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An organization's subscription to FLI. The plan in force is on the
 * organization; `next_plan` takes its place when the period renews, or at
 * `next_plan_at` when the period it begins with is already paid for.
 * `billing_workspace_id` is the client of the organization that sells FLI
 * under which this customer is invoiced.
 * Changed only by App\Services\Platform\SubscriptionManager, which audits
 * every change.
 *
 * Not tenant-scoped on purpose, like memberships: platform administrators
 * see every organization's. Tenant screens read only their own.
 */
#[Fillable([
    'organization_id', 'status', 'status_since', 'billing_interval', 'current_period_start', 'current_period_end',
    'next_plan', 'next_plan_at', 'cancel_at_period_end', 'cancel_reason', 'cancelled_at', 'last_reminder', 'billing_workspace_id',
])]
class Subscription extends Model
{
    /** @use HasFactory<SubscriptionFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => SubscriptionStatus::class,
            'status_since' => 'immutable_datetime',
            'billing_interval' => BillingInterval::class,
            'current_period_start' => 'immutable_datetime',
            'current_period_end' => 'immutable_datetime',
            'next_plan' => Plan::class,
            'next_plan_at' => 'immutable_datetime',
            'cancel_at_period_end' => 'boolean',
            'cancelled_at' => 'immutable_datetime',
        ];
    }

    /**
     * Whether the platform manages it without an end: it never lapses, and
     * only a platform administrator changes it.
     */
    public function isManaged(): bool
    {
        return $this->status === SubscriptionStatus::Active && $this->current_period_end === null;
    }

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}

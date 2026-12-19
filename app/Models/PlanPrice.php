<?php

namespace App\Models;

use App\Concerns\RecordsAuditTrail;
use App\Enums\BillingInterval;
use App\Enums\Plan;
use Database\Factories\PlanPriceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * What a plan costs a month or a year, before tax, set by platform
 * administrators. A changed price applies to payment pages opened after
 * it; periods already paid for keep theirs.
 */
#[Fillable(['plan', 'billing_interval', 'currency', 'amount'])]
class PlanPrice extends Model
{
    /** @use HasFactory<PlanPriceFactory> */
    use HasFactory, RecordsAuditTrail;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'plan' => Plan::class,
            'billing_interval' => BillingInterval::class,
            'amount' => 'decimal:2',
        ];
    }

    /**
     * The audit trail names a price by its plan and interval.
     *
     * @return Attribute<string, never>
     */
    protected function name(): Attribute
    {
        return Attribute::get(fn (): string => $this->plan->getLabel().', '.mb_strtolower($this->billing_interval->getLabel()));
    }
}

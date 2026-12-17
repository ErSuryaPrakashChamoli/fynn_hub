<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use App\Concerns\RecordsAuditTrail;
use App\Enums\InvoiceStatus;
use App\Enums\TaxMode;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Database\Factories\InvoiceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An invoice to a client. Amounts are kept to the paisa (or cent) and
 * worked out by App\Services\Finance\InvoiceCalculator; a draft changes
 * freely, an issued invoice only receives payments and credit notes, or is
 * voided. It is paid once payments and credit notes cover its total.
 *
 * `tax_breakdown`: list of {label, rate, amount} (CGST 9%, SGST 9%, IGST 18%...).
 * `seller` / `buyer`: the parties' names, addresses and tax IDs at issue.
 */
#[Fillable([
    'organization_id', 'workspace_id', 'service_agreement_id', 'period_start', 'number', 'status', 'currency', 'tax_mode', 'place_of_supply',
    'issue_date', 'due_date', 'subtotal', 'tax_total', 'total', 'amount_paid', 'tax_breakdown', 'seller', 'buyer', 'notes',
    'issued_at', 'issued_by_user_id', 'sent_at', 'reminders_sent', 'last_reminded_at', 'voided_at', 'void_reason', 'created_by_user_id',
])]
class Invoice extends Model
{
    /** @use HasFactory<InvoiceFactory> */
    use BelongsToOrganization, BelongsToWorkspace, HasFactory, RecordsAuditTrail;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'period_start' => 'date',
            'status' => InvoiceStatus::class,
            'tax_mode' => TaxMode::class,
            'issue_date' => 'date',
            'due_date' => 'date',
            'subtotal' => 'decimal:2',
            'tax_total' => 'decimal:2',
            'total' => 'decimal:2',
            'amount_paid' => 'decimal:2',
            'amount_credited' => 'decimal:2',
            'tax_breakdown' => 'array',
            'seller' => 'array',
            'buyer' => 'array',
            'issued_at' => 'datetime',
            'sent_at' => 'datetime',
            'reminders_sent' => 'integer',
            'last_reminded_at' => 'datetime',
            'voided_at' => 'datetime',
        ];
    }

    /**
     * The audit trail and screens name an invoice by its number, or as a
     * draft.
     *
     * @return Attribute<string, never>
     */
    protected function name(): Attribute
    {
        return Attribute::get(fn (): string => $this->number ?? 'Draft #'.$this->getKey());
    }

    /**
     * What is still owed, to the paisa: the total less payments and credit
     * notes. Below zero when credit notes followed payment, as the amount
     * to refund.
     */
    public function balanceMinor(): int
    {
        return self::toMinor($this->total) - self::toMinor($this->amount_paid) - self::toMinor($this->amount_credited);
    }

    public function balance(): float
    {
        return $this->balanceMinor() / 100;
    }

    public function isEditable(): bool
    {
        return $this->status === InvoiceStatus::Draft;
    }

    /**
     * Issued, not fully paid, and past its due date in the organization's
     * calendar.
     */
    public function isOverdue(): bool
    {
        return $this->status === InvoiceStatus::Issued
            && $this->due_date !== null
            && $this->due_date->toDateString() < CarbonImmutable::today(TenantContext::timezone())->toDateString();
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeOverdue(Builder $query): void
    {
        $query->where('status', InvoiceStatus::Issued)
            ->whereDate('due_date', '<', CarbonImmutable::today(TenantContext::timezone())->toDateString());
    }

    /**
     * An amount stored as a decimal string, in minor units.
     */
    public static function toMinor(mixed $amount): int
    {
        return (int) round(((float) ($amount ?? 0)) * 100);
    }

    /**
     * @return HasMany<InvoiceLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(InvoiceLine::class)->orderBy('position')->orderBy('id');
    }

    /**
     * @return HasMany<InvoicePayment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(InvoicePayment::class)->orderBy('received_on')->orderBy('id');
    }

    /**
     * @return HasMany<CreditNote, $this>
     */
    public function creditNotes(): HasMany
    {
        return $this->hasMany(CreditNote::class)->orderBy('id');
    }

    /**
     * @return BelongsTo<ServiceAgreement, $this>
     */
    public function agreement(): BelongsTo
    {
        return $this->belongsTo(ServiceAgreement::class, 'service_agreement_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function issuedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by_user_id');
    }
}

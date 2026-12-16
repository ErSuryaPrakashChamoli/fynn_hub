<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use App\Concerns\RecordsAuditTrail;
use App\Enums\TaxMode;
use Database\Factories\CreditNoteFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A credit note: takes back part or all of an issued invoice's taxable
 * value and tax, with its own number, issued by
 * App\Services\Finance\CreditNotes and never changed afterwards.
 *
 * `tax_breakdown`, `seller` and `buyer` are as on an invoice; the parties
 * and tax treatment are the invoice's.
 */
#[Fillable([
    'organization_id', 'workspace_id', 'invoice_id', 'number', 'issue_date', 'reason', 'currency', 'tax_mode', 'place_of_supply',
    'subtotal', 'tax_total', 'total', 'tax_breakdown', 'seller', 'buyer', 'issued_by_user_id',
])]
class CreditNote extends Model
{
    /** @use HasFactory<CreditNoteFactory> */
    use BelongsToOrganization, BelongsToWorkspace, HasFactory, RecordsAuditTrail;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'issue_date' => 'date',
            'tax_mode' => TaxMode::class,
            'subtotal' => 'decimal:2',
            'tax_total' => 'decimal:2',
            'total' => 'decimal:2',
            'tax_breakdown' => 'array',
            'seller' => 'array',
            'buyer' => 'array',
        ];
    }

    /**
     * The audit trail and screens name a credit note by its number.
     *
     * @return Attribute<string, never>
     */
    protected function name(): Attribute
    {
        return Attribute::get(fn (): string => (string) $this->number);
    }

    /**
     * @return BelongsTo<Invoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /**
     * @return HasMany<CreditNoteLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(CreditNoteLine::class)->orderBy('id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function issuedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by_user_id');
    }
}

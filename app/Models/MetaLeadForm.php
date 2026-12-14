<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\RecordsAuditTrail;
use Database\Factories\MetaLeadFormFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A Meta Instant Form. `loan_product_id` is the product its leads are for
 * when the form does not ask.
 */
#[Fillable(['meta_page_id', 'form_id', 'name', 'status', 'locale', 'questions', 'loan_product_id', 'is_active', 'last_synced_at', 'last_lead_at'])]
class MetaLeadForm extends Model
{
    /** @use HasFactory<MetaLeadFormFactory> */
    use BelongsToOrganization, HasFactory, RecordsAuditTrail;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'questions' => 'array',
            'is_active' => 'boolean',
            'last_synced_at' => 'datetime',
            'last_lead_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<MetaPage, $this>
     */
    public function page(): BelongsTo
    {
        return $this->belongsTo(MetaPage::class, 'meta_page_id');
    }

    /**
     * @return BelongsTo<LoanProduct, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(LoanProduct::class, 'loan_product_id');
    }

    /**
     * @return HasMany<SourceFieldMapping, $this>
     */
    public function fieldMappings(): HasMany
    {
        return $this->hasMany(SourceFieldMapping::class);
    }
}

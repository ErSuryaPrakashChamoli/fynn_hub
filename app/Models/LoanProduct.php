<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\RecordsAuditTrail;
use Database\Factories\LoanProductFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * FynnHub's canonical loan product. `lms_code` is the FYNN-ON `loan_applied`
 * value it is sent as (null: not sent as a product).
 */
#[Fillable(['code', 'name', 'lms_code', 'is_active', 'sort_order'])]
class LoanProduct extends Model
{
    /** @use HasFactory<LoanProductFactory> */
    use BelongsToOrganization, HasFactory, RecordsAuditTrail;

    /**
     * The FYNN-ON `loan_applied` codes the LMS accepts.
     *
     * @var list<string>
     */
    public const array LmsCodes = ['personal_loan', 'business_loan', 'home_loan', 'car_loan', 'education_loan', 'gold_loan', 'lap', 'credit_card', 'overdraft', 'other'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /**
     * @return HasMany<ProductAlias, $this>
     */
    public function aliases(): HasMany
    {
        return $this->hasMany(ProductAlias::class);
    }

    /**
     * @return HasMany<Lead, $this>
     */
    public function leads(): HasMany
    {
        return $this->hasMany(Lead::class);
    }
}

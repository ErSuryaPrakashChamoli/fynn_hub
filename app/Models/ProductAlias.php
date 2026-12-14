<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\RecordsAuditTrail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Another name a source uses for a product (a website slug, a Meta form
 * answer...). Aliases are stored normalised: see ProductResolver::normalise().
 */
#[Fillable(['loan_product_id', 'alias'])]
class ProductAlias extends Model
{
    use BelongsToOrganization, RecordsAuditTrail;

    /**
     * @return BelongsTo<LoanProduct, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(LoanProduct::class, 'loan_product_id');
    }
}

<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The changes feed. Its auto-increment id is the cursor clients page with
 * (`GET /api/v1/leads/changes?after=<id>`).
 */
#[Fillable(['lead_id', 'type'])]
class LeadUpdate extends Model
{
    use BelongsToOrganization;

    public const UPDATED_AT = null;

    /**
     * @return BelongsTo<Lead, $this>
     */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }
}

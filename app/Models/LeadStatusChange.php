<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Enums\StatusHistoryKind;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The lead's status history: intake, distribution and LMS changes.
 */
#[Fillable(['lead_id', 'kind', 'from_value', 'to_value', 'label', 'description', 'lms_event_id', 'user_id', 'occurred_at'])]
class LeadStatusChange extends Model
{
    use BelongsToOrganization;

    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => StatusHistoryKind::class,
            'occurred_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Lead, $this>
     */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

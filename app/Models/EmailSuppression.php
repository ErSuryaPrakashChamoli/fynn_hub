<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Enums\SuppressionReason;
use Database\Factories\EmailSuppressionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An email address the organisation no longer sends to, known by its keyed
 * hash; lifted ones stay as a record.
 */
#[Fillable([
    'organization_id', 'email_hash', 'masked_email', 'reason', 'source', 'detail', 'created_by_user_id', 'suppressed_at',
    'lifted_at', 'lifted_by_user_id', 'lift_note',
])]
class EmailSuppression extends Model
{
    /** @use HasFactory<EmailSuppressionFactory> */
    use BelongsToOrganization, HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'reason' => SuppressionReason::class,
            'suppressed_at' => 'datetime',
            'lifted_at' => 'datetime',
        ];
    }

    public function isActive(): bool
    {
        return $this->lifted_at === null;
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('lifted_at');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function liftedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'lifted_by_user_id');
    }
}

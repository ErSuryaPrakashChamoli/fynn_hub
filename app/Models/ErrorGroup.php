<?php

namespace App\Models;

use App\Enums\ErrorStatus;
use Database\Factories\ErrorGroupFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One kind of error in FLI's own code, however often it happened (see
 * ErrorTracker). It belongs to the platform, not to an organization.
 */
#[Fillable([
    'fingerprint', 'type', 'message', 'location', 'trace', 'happened_in', 'last_organization_id', 'status', 'occurrences',
    'first_seen_at', 'last_seen_at', 'opened_at', 'closed_at', 'closed_by_user_id',
])]
class ErrorGroup extends Model
{
    /** @use HasFactory<ErrorGroupFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ErrorStatus::class,
            'occurrences' => 'integer',
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'opened_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    /**
     * The exception's name without its namespace.
     */
    public function name(): string
    {
        return class_basename($this->type);
    }

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function lastOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'last_organization_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by_user_id');
    }
}

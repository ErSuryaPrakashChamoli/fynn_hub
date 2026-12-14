<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Enums\AlertSeverity;
use App\Enums\AlertStatus;
use App\Enums\Integration;
use Database\Factories\AlertFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An operational alert. One open alert exists per `key`; repeats increase
 * `occurrences` instead of creating new alerts.
 */
#[Fillable(['organization_id',
    'key', 'integration', 'severity', 'status', 'title', 'message', 'context', 'occurrences', 'first_seen_at',
    'last_seen_at', 'acknowledged_by', 'acknowledged_at', 'resolved_at', 'notified_at',
])]
class Alert extends Model
{
    /** @use HasFactory<AlertFactory> */
    use BelongsToOrganization, HasFactory;

    public function organizationIsOptional(): bool
    {
        return true;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'integration' => Integration::class,
            'severity' => AlertSeverity::class,
            'status' => AlertStatus::class,
            'context' => 'array',
            'occurrences' => 'integer',
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'acknowledged_at' => 'datetime',
            'resolved_at' => 'datetime',
            'notified_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function acknowledgedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acknowledged_by');
    }
}

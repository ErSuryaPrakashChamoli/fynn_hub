<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Enums\ConversionResult;
use App\Enums\DeliveryStatus;
use App\Enums\DeliveryTarget;
use Database\Factories\OutboundDeliveryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The outbox: one message FynnHub must deliver to another system, with its
 * fixed idempotency key, retry schedule and attempt history. A conversion
 * also keeps its `result`: what the ad platform made of it after taking it,
 * where the platform says (Google Ads).
 */
#[Fillable([
    'target', 'lead_id', 'event', 'idempotency_key', 'payload', 'status', 'attempts', 'next_attempt_at',
    'first_attempted_at', 'last_attempted_at', 'completed_at', 'last_http_status', 'last_error', 'remote_id',
    'response_body', 'result', 'result_detail', 'result_checks', 'result_check_at', 'result_at',
])]
#[Hidden(['payload'])]
class OutboundDelivery extends Model
{
    /** @use HasFactory<OutboundDeliveryFactory> */
    use BelongsToOrganization, HasFactory, HasUlids;

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'target' => DeliveryTarget::class,
            'status' => DeliveryStatus::class,
            'payload' => 'encrypted:array',
            'attempts' => 'integer',
            'next_attempt_at' => 'datetime',
            'first_attempted_at' => 'datetime',
            'last_attempted_at' => 'datetime',
            'completed_at' => 'datetime',
            'response_body' => 'array',
            'result' => ConversionResult::class,
            'result_checks' => 'integer',
            'result_check_at' => 'datetime',
            'result_at' => 'datetime',
        ];
    }

    /**
     * Deliveries whose next attempt is due now.
     *
     * @param  Builder<self>  $query
     */
    public function scopeDue(Builder $query): void
    {
        $query->whereIn('status', [DeliveryStatus::Pending, DeliveryStatus::Retrying])
            ->where(fn (Builder $query) => $query->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()));
    }

    /**
     * @return BelongsTo<Lead, $this>
     */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    /**
     * @return HasMany<DeliveryAttempt, $this>
     */
    public function attemptLog(): HasMany
    {
        return $this->hasMany(DeliveryAttempt::class)->latest('id');
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['outbound_delivery_id', 'attempt', 'outcome', 'http_status', 'duration_ms', 'error', 'response_excerpt', 'triggered_by', 'attempted_at'])]
#[WithoutTimestamps]
class DeliveryAttempt extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'attempted_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<OutboundDelivery, $this>
     */
    public function delivery(): BelongsTo
    {
        return $this->belongsTo(OutboundDelivery::class, 'outbound_delivery_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function triggeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'triggered_by');
    }
}

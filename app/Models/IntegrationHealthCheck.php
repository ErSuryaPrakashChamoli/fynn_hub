<?php

namespace App\Models;

use App\Enums\HealthStatus;
use App\Enums\Integration;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['integration', 'status', 'latency_ms', 'message', 'details', 'checked_at'])]
#[WithoutTimestamps]
class IntegrationHealthCheck extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'integration' => Integration::class,
            'status' => HealthStatus::class,
            'details' => 'array',
            'checked_at' => 'datetime',
        ];
    }

    public static function latestFor(Integration $integration): ?self
    {
        return static::query()->where('integration', $integration)->latest('checked_at')->latest('id')->first();
    }
}

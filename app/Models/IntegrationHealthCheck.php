<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Enums\HealthStatus;
use App\Enums\Integration;
use App\Support\Tenancy\OrganizationScope;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['organization_id', 'integration', 'status', 'latency_ms', 'message', 'details', 'checked_at'])]
#[WithoutTimestamps]
class IntegrationHealthCheck extends Model
{
    use BelongsToOrganization;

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
            'status' => HealthStatus::class,
            'details' => 'array',
            'checked_at' => 'datetime',
        ];
    }

    /**
     * The latest check of an integration for the current organization. The
     * queue is shared infrastructure, so its check is the platform's.
     */
    public static function latestFor(Integration $integration): ?self
    {
        $query = $integration === Integration::Queue
            ? static::query()->withoutGlobalScope(OrganizationScope::class)->whereNull('organization_id')
            : static::query();

        return $query->where('integration', $integration)->latest('checked_at')->latest('id')->first();
    }
}

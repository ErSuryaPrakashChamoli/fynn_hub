<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Enums\DistributionStrategy;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An immutable snapshot of a policy's rules. Decisions point at it.
 */
#[Fillable(['organization_id', 'distribution_policy_id', 'version', 'strategy', 'settings', 'conditions', 'fallback_strategy', 'created_by', 'created_at'])]
class DistributionPolicyVersion extends Model
{
    use BelongsToOrganization;

    public const null UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'strategy' => DistributionStrategy::class,
            'fallback_strategy' => DistributionStrategy::class,
            'settings' => 'array',
            'conditions' => 'array',
        ];
    }

    public function setting(string $key, mixed $default = null): mixed
    {
        return data_get($this->settings ?? [], $key, $default);
    }

    /**
     * @return BelongsTo<DistributionPolicy, $this>
     */
    public function policy(): BelongsTo
    {
        return $this->belongsTo(DistributionPolicy::class, 'distribution_policy_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}

<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\RecordsAuditTrail;
use App\Enums\DistributionStrategy;
use Database\Factories\DistributionPolicyFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A routing rule: which leads it applies to (conditions), how they are
 * routed (strategy and its settings) and what happens when that fails
 * (fallback). Changed only through PolicyManager, which versions it.
 *
 * Conditions: `source_codes`, `product_ids`, `workspace_ids`,
 * `marketing_campaign_ids` (each empty means any; a campaign takes the
 * leads its report counts) and `schedule` (`days` 1–7, `from`/`to`
 * "HH:MM", in the organization's timezone; `to` earlier than `from` spans
 * midnight; or only `hours`, `during` or `outside` the organization's
 * working hours). Settings of first come first served and the weighted draw may
 * hold `teams`: only employees the LMS lists in them are chosen.
 */
#[Fillable(['organization_id', 'name', 'description', 'priority', 'is_active', 'strategy', 'settings', 'conditions', 'fallback_strategy', 'current_version', 'created_by'])]
class DistributionPolicy extends Model
{
    /** @use HasFactory<DistributionPolicyFactory> */
    use BelongsToOrganization, HasFactory, RecordsAuditTrail;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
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
     * @return HasMany<DistributionPolicyVersion, $this>
     */
    public function versions(): HasMany
    {
        return $this->hasMany(DistributionPolicyVersion::class);
    }

    /**
     * @return HasOne<DistributionPolicyVersion, $this>
     */
    public function currentVersion(): HasOne
    {
        return $this->hasOne(DistributionPolicyVersion::class)->ofMany('version', 'max');
    }

    /**
     * @return HasMany<DistributionDecision, $this>
     */
    public function decisions(): HasMany
    {
        return $this->hasMany(DistributionDecision::class);
    }
}

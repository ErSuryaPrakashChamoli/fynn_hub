<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Enums\ExperimentStatus;
use App\Enums\WebsiteEventType;
use Database\Factories\WebsiteExperimentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An A/B test on a website. `variants`: [{key, label, weight}], weights
 * adding up to 100, the first being the control. A visitor counts as
 * converted when they reach the goal (`goal_event`, matching `goal_value`)
 * after first seeing the experiment.
 */
#[Fillable(['organization_id', 'website_id', 'key', 'name', 'status', 'variants', 'goal_event', 'goal_value', 'created_by_user_id'])]
class WebsiteExperiment extends Model
{
    /** @use HasFactory<WebsiteExperimentFactory> */
    use BelongsToOrganization, HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ExperimentStatus::class,
            'variants' => 'array',
            'goal_event' => WebsiteEventType::class,
            'started_at' => 'datetime',
            'stopped_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Website, $this>
     */
    public function website(): BelongsTo
    {
        return $this->belongsTo(Website::class);
    }

    /**
     * @return HasMany<WebsiteExperimentExposure, $this>
     */
    public function exposures(): HasMany
    {
        return $this->hasMany(WebsiteExperimentExposure::class);
    }

    /**
     * @return list<string>
     */
    public function variantKeys(): array
    {
        return array_values(array_map(fn (array $variant): string => (string) $variant['key'], (array) $this->variants));
    }
}

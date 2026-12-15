<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The variant a visitor saw first in an experiment.
 */
#[Fillable(['organization_id', 'website_experiment_id', 'visitor_id', 'variant_key', 'first_seen_at'])]
class WebsiteExperimentExposure extends Model
{
    use BelongsToOrganization;

    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'first_seen_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<WebsiteExperiment, $this>
     */
    public function experiment(): BelongsTo
    {
        return $this->belongsTo(WebsiteExperiment::class, 'website_experiment_id');
    }
}

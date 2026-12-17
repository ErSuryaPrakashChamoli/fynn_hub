<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Enums\CreatorAudienceSource;
use App\Enums\CreatorFileKind;
use App\Enums\CreatorPlatform;
use Database\Factories\CreatorAudienceReportFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Who follows one of a creator's profiles, as of a day and from a stated
 * source. `age_bands` maps a band ("18-24") to its share; `top_cities` is
 * a list of {city, percent}. Shares are percentages.
 */
#[Fillable([
    'organization_id', 'creator_id', 'platform', 'handle', 'as_of', 'source', 'followers', 'average_views', 'engagement_rate',
    'female_percent', 'male_percent', 'age_bands', 'top_cities', 'india_percent', 'notes', 'recorded_by_user_id',
])]
class CreatorAudienceReport extends Model
{
    /** @use HasFactory<CreatorAudienceReportFactory> */
    use BelongsToOrganization, HasFactory;

    /**
     * The age bands platforms report.
     */
    public const array AgeBands = ['13-17', '18-24', '25-34', '35-44', '45-54', '55+'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'platform' => CreatorPlatform::class,
            'source' => CreatorAudienceSource::class,
            'as_of' => 'date',
            'followers' => 'integer',
            'average_views' => 'integer',
            'engagement_rate' => 'float',
            'female_percent' => 'float',
            'male_percent' => 'float',
            'age_bands' => 'array',
            'top_cities' => 'array',
            'india_percent' => 'float',
        ];
    }

    /**
     * @return BelongsTo<Creator, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(Creator::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_user_id');
    }

    /**
     * @return HasOne<CreatorFile, $this>
     */
    public function evidence(): HasOne
    {
        return $this->hasOne(CreatorFile::class)->where('kind', CreatorFileKind::Audience);
    }
}

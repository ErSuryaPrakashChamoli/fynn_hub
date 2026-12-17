<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Enums\SeoDevice;
use Database\Factories\SeoKeywordFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A search term tracked for a project, per location ('' = any) and device,
 * optionally in a group (a product, a theme, the brand).
 */
#[Fillable(['organization_id', 'seo_project_id', 'keyword', 'group', 'location', 'device', 'target_url', 'is_active'])]
class SeoKeyword extends Model
{
    /** @use HasFactory<SeoKeywordFactory> */
    use BelongsToOrganization, HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'device' => SeoDevice::class,
            'is_active' => 'boolean',
            'rank_task_posted_at' => 'datetime',
            'rank_checked_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<SeoProject, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(SeoProject::class, 'seo_project_id');
    }

    /**
     * @return HasMany<SeoRanking, $this>
     */
    public function rankings(): HasMany
    {
        return $this->hasMany(SeoRanking::class);
    }

    /**
     * @return HasOne<SeoRanking, $this>
     */
    public function latestRanking(): HasOne
    {
        return $this->hasOne(SeoRanking::class)->ofMany(['date' => 'max', 'id' => 'max']);
    }
}

<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A competitor's position for a tracked keyword on a day; null when it
 * does not rank.
 */
#[Fillable(['organization_id', 'seo_competitor_id', 'seo_keyword_id', 'date', 'position', 'url'])]
class SeoCompetitorRanking extends Model
{
    use BelongsToOrganization;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'date' => 'date',
            'position' => 'float',
        ];
    }

    /**
     * @return BelongsTo<SeoCompetitor, $this>
     */
    public function competitor(): BelongsTo
    {
        return $this->belongsTo(SeoCompetitor::class, 'seo_competitor_id');
    }

    /**
     * @return BelongsTo<SeoKeyword, $this>
     */
    public function keyword(): BelongsTo
    {
        return $this->belongsTo(SeoKeyword::class, 'seo_keyword_id');
    }
}

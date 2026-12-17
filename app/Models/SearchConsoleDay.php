<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use Database\Factories\SearchConsoleDayFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An SEO project's Google Search clicks, impressions and average position
 * for one day, as Search Console reported them.
 */
#[Fillable(['organization_id', 'seo_project_id', 'date', 'clicks', 'impressions', 'position'])]
class SearchConsoleDay extends Model
{
    /** @use HasFactory<SearchConsoleDayFactory> */
    use BelongsToOrganization, HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'date' => 'date',
            'clicks' => 'integer',
            'impressions' => 'integer',
            'position' => 'float',
        ];
    }

    /**
     * @return BelongsTo<SeoProject, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(SeoProject::class, 'seo_project_id');
    }
}

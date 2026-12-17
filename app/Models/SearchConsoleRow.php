<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Enums\SearchConsoleDimension;
use Database\Factories\SearchConsoleRowFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One of an SEO project's most clicked search queries or pages on one day,
 * as Search Console reported it. `value_hash` keys the query or address.
 */
#[Fillable(['organization_id', 'seo_project_id', 'date', 'dimension', 'value', 'value_hash', 'clicks', 'impressions', 'position'])]
class SearchConsoleRow extends Model
{
    /** @use HasFactory<SearchConsoleRowFactory> */
    use BelongsToOrganization, HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'date' => 'date',
            'dimension' => SearchConsoleDimension::class,
            'clicks' => 'integer',
            'impressions' => 'integer',
            'position' => 'float',
        ];
    }

    public static function hashOf(string $value): string
    {
        return hash('sha256', $value);
    }

    /**
     * @return BelongsTo<SeoProject, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(SeoProject::class, 'seo_project_id');
    }
}

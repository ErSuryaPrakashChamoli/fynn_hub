<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A keyword's position on one day; null when it was not in the results
 * checked. `source`: where it came from ('import').
 */
#[Fillable(['organization_id', 'seo_keyword_id', 'date', 'position', 'url', 'search_volume', 'source'])]
class SeoRanking extends Model
{
    use BelongsToOrganization;

    public const string SourceImport = 'import';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'date' => 'date',
            'position' => 'float',
            'search_volume' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<SeoKeyword, $this>
     */
    public function keyword(): BelongsTo
    {
        return $this->belongsTo(SeoKeyword::class, 'seo_keyword_id');
    }
}

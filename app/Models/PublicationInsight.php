<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use App\Enums\InsightSource;
use Database\Factories\PublicationInsightFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Figures of a published post as of a day, read from the platform or
 * entered from its insights. Counts are lifetime totals on that day;
 * unknown figures are null.
 */
#[Fillable([
    'organization_id', 'workspace_id', 'publication_id', 'as_of', 'source', 'reach', 'views', 'likes', 'comments', 'shares', 'saves', 'clicks',
    'note', 'recorded_by_user_id',
])]
class PublicationInsight extends Model
{
    /** @use HasFactory<PublicationInsightFactory> */
    use BelongsToOrganization, BelongsToWorkspace, HasFactory;

    /**
     * The figures kept for a post, in display order.
     */
    public const array Figures = ['reach', 'views', 'likes', 'comments', 'shares', 'saves', 'clicks'];

    /**
     * The figures that make up engagement.
     */
    public const array Engagement = ['likes', 'comments', 'shares', 'saves'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'as_of' => 'date',
            'source' => InsightSource::class,
            'reach' => 'integer',
            'views' => 'integer',
            'likes' => 'integer',
            'comments' => 'integer',
            'shares' => 'integer',
            'saves' => 'integer',
            'clicks' => 'integer',
        ];
    }

    /**
     * Likes (reactions on Facebook), comments, shares and saves, or null
     * when none of them is known.
     */
    public function engagements(): ?int
    {
        $known = array_filter(array_map(fn (string $figure): ?int => $this->{$figure}, self::Engagement), fn (?int $value): bool => $value !== null);

        return $known === [] ? null : (int) array_sum($known);
    }

    /**
     * @return BelongsTo<Publication, $this>
     */
    public function publication(): BelongsTo
    {
        return $this->belongsTo(Publication::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_user_id');
    }
}

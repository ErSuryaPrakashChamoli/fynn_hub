<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Enums\ReviewDecision;
use App\Enums\ReviewStage;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One review decision on a content version, internal or by the client.
 */
#[Fillable(['organization_id', 'content_item_id', 'version_number', 'stage', 'decision', 'comment', 'user_id'])]
class ContentReview extends Model
{
    use BelongsToOrganization;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'version_number' => 'integer',
            'stage' => ReviewStage::class,
            'decision' => ReviewDecision::class,
        ];
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeVisibleToClient(Builder $query): void
    {
        $query->where('stage', ReviewStage::Client);
    }

    /**
     * @return BelongsTo<ContentItem, $this>
     */
    public function contentItem(): BelongsTo
    {
        return $this->belongsTo(ContentItem::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}

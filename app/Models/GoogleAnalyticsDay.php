<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use Database\Factories\GoogleAnalyticsDayFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A website's GA4 figures for one day, channel group, source and medium,
 * as the GA4 Data API reported them. Each figure adds up across rows.
 * `dimensions_hash` keys the channel group, source and medium exactly.
 */
#[Fillable(['organization_id', 'website_id', 'date', 'channel_group', 'source', 'medium', 'dimensions_hash', 'sessions', 'new_users', 'page_views', 'engaged_sessions', 'key_events'])]
class GoogleAnalyticsDay extends Model
{
    /** @use HasFactory<GoogleAnalyticsDayFactory> */
    use BelongsToOrganization, HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'date' => 'date',
            'sessions' => 'integer',
            'new_users' => 'integer',
            'page_views' => 'integer',
            'engaged_sessions' => 'integer',
            'key_events' => 'float',
        ];
    }

    public static function hashOf(string $channelGroup, string $source, string $medium): string
    {
        return hash('sha256', $channelGroup."\n".$source."\n".$medium);
    }

    /**
     * @return BelongsTo<Website, $this>
     */
    public function website(): BelongsTo
    {
        return $this->belongsTo(Website::class);
    }
}

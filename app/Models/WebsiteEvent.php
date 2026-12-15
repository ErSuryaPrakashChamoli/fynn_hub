<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Enums\WebsiteEventType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One thing a visitor did on a website. Visitor and session IDs are random
 * values made by the snippet; no IP address or form content is stored.
 */
#[Fillable([
    'organization_id', 'website_id', 'occurred_at', 'event', 'visitor_id', 'session_id', 'path', 'form_key', 'label',
    'utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'referrer_host', 'device', 'experiment_key', 'variant_key',
])]
class WebsiteEvent extends Model
{
    use BelongsToOrganization;

    public const string DeviceDesktop = 'desktop';

    public const string DeviceMobile = 'mobile';

    public const string DeviceTablet = 'tablet';

    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
            'event' => WebsiteEventType::class,
        ];
    }

    /**
     * @return BelongsTo<Website, $this>
     */
    public function website(): BelongsTo
    {
        return $this->belongsTo(Website::class);
    }
}

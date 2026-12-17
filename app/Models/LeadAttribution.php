<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Marketing attribution of one submission: UTM tags and landing page for web
 * leads; campaign, ad set, ad and form for Meta leads; and the ad click and
 * analytics identifiers that came with it (`click_ids`, see
 * App\Support\ClickIdentifiers).
 */
#[Fillable([
    'lead_submission_id', 'lead_id', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content',
    'page_url', 'page_path', 'referrer', 'platform', 'campaign_id', 'campaign_name', 'adset_id', 'adset_name',
    'ad_id', 'ad_name', 'form_id', 'form_name', 'is_organic', 'click_ids',
])]
class LeadAttribution extends Model
{
    use BelongsToOrganization;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_organic' => 'boolean',
            'click_ids' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Lead, $this>
     */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    /**
     * @return BelongsTo<LeadSubmission, $this>
     */
    public function submission(): BelongsTo
    {
        return $this->belongsTo(LeadSubmission::class, 'lead_submission_id');
    }
}

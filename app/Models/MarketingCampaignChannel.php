<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use App\Enums\MarketingChannelKind;
use Database\Factories\MarketingCampaignChannelFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One part of a cross-channel campaign. Ad campaigns, ad sets and ads are
 * named by the keys their spend is stored under in `ad_spend_snapshots`
 * (an ad set's row carries its campaign's key, an ad's both) and may have
 * a budget in the ad account's currency.
 */
#[Fillable([
    'organization_id', 'workspace_id', 'marketing_campaign_id', 'kind', 'link_key', 'label', 'ad_account_id', 'campaign_key', 'adset_key', 'ad_key',
    'utm_campaign', 'campaign_id', 'creator_campaign_id', 'content_item_id', 'budget',
])]
class MarketingCampaignChannel extends Model
{
    /** @use HasFactory<MarketingCampaignChannelFactory> */
    use BelongsToOrganization, BelongsToWorkspace, HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => MarketingChannelKind::class,
            'budget' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<MarketingCampaign, $this>
     */
    public function marketingCampaign(): BelongsTo
    {
        return $this->belongsTo(MarketingCampaign::class);
    }

    /**
     * @return BelongsTo<AdAccount, $this>
     */
    public function adAccount(): BelongsTo
    {
        return $this->belongsTo(AdAccount::class);
    }

    /**
     * @return BelongsTo<Campaign, $this>
     */
    public function messageCampaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class, 'campaign_id');
    }

    /**
     * @return BelongsTo<CreatorCampaign, $this>
     */
    public function creatorCampaign(): BelongsTo
    {
        return $this->belongsTo(CreatorCampaign::class);
    }

    /**
     * @return BelongsTo<ContentItem, $this>
     */
    public function contentItem(): BelongsTo
    {
        return $this->belongsTo(ContentItem::class);
    }
}

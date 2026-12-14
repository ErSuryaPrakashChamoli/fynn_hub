<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use App\Enums\AdDataSource;
use Database\Factories\AdSpendSnapshotFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One campaign's figures for one day, as the platform reported them, with
 * their provenance: the import or API sync that wrote them and when.
 */
#[Fillable([
    'organization_id', 'workspace_id', 'ad_account_id', 'date', 'campaign_key', 'campaign_id', 'campaign_name', 'spend', 'impressions',
    'clicks', 'reported_leads', 'currency', 'source', 'ad_spend_import_id', 'fetched_at',
])]
class AdSpendSnapshot extends Model
{
    /** @use HasFactory<AdSpendSnapshotFactory> */
    use BelongsToOrganization, BelongsToWorkspace, HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'date' => 'date',
            'spend' => 'decimal:2',
            'impressions' => 'integer',
            'clicks' => 'integer',
            'reported_leads' => 'integer',
            'source' => AdDataSource::class,
            'fetched_at' => 'datetime',
        ];
    }

    /**
     * The key a campaign is stored under: its id, or its name when the
     * export has no id.
     */
    public static function campaignKey(?string $campaignId, ?string $campaignName): ?string
    {
        if (filled($campaignId)) {
            return mb_substr(trim($campaignId), 0, 150);
        }

        return filled($campaignName) ? mb_substr('name:'.mb_strtolower(trim($campaignName)), 0, 150) : null;
    }

    /**
     * @return BelongsTo<AdAccount, $this>
     */
    public function adAccount(): BelongsTo
    {
        return $this->belongsTo(AdAccount::class);
    }
}

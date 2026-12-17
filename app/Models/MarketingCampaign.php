<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use App\Concerns\RecordsAuditTrail;
use Database\Factories\MarketingCampaignFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One campaign across channels: the ad campaigns, ad sets and ads, UTM
 * campaign values, message campaigns, creator campaigns and content that
 * make it up. `budget` and the value of a confirmed outcome (a fixed
 * amount per disbursed loan, a percentage of the amount disbursed) are in
 * `currency`.
 */
#[Fillable(['organization_id', 'workspace_id', 'name', 'objective', 'starts_on', 'ends_on', 'currency', 'budget', 'outcome_value_fixed', 'outcome_value_percent', 'created_by_user_id'])]
class MarketingCampaign extends Model
{
    /** @use HasFactory<MarketingCampaignFactory> */
    use BelongsToOrganization, BelongsToWorkspace, HasFactory, RecordsAuditTrail;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_on' => 'date',
            'ends_on' => 'date',
            'budget' => 'decimal:2',
            'outcome_value_fixed' => 'decimal:2',
            'outcome_value_percent' => 'decimal:3',
        ];
    }

    /**
     * @return HasMany<MarketingCampaignChannel, $this>
     */
    public function channels(): HasMany
    {
        return $this->hasMany(MarketingCampaignChannel::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}

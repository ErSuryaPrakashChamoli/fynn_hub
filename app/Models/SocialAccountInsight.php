<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use App\Enums\InsightSource;
use Database\Factories\SocialAccountInsightFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Followers of a social account as of a day, read from the platform or
 * entered from its insights.
 */
#[Fillable(['organization_id', 'workspace_id', 'social_account_id', 'as_of', 'source', 'followers', 'note', 'recorded_by_user_id'])]
class SocialAccountInsight extends Model
{
    /** @use HasFactory<SocialAccountInsightFactory> */
    use BelongsToOrganization, BelongsToWorkspace, HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'as_of' => 'date',
            'source' => InsightSource::class,
            'followers' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<SocialAccount, $this>
     */
    public function socialAccount(): BelongsTo
    {
        return $this->belongsTo(SocialAccount::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_user_id');
    }
}

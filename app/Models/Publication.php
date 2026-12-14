<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use App\Enums\PublicationMode;
use App\Enums\PublicationStatus;
use Database\Factories\PublicationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One post of approved content to one account. `payload` is exactly what
 * is sent: {text, asset_ids, link_url}.
 */
#[Fillable([
    'organization_id', 'workspace_id', 'content_item_id', 'social_account_id', 'content_version', 'mode', 'status', 'scheduled_for',
    'payload', 'idempotency_key', 'created_by_user_id',
])]
class Publication extends Model
{
    /** @use HasFactory<PublicationFactory> */
    use BelongsToOrganization, BelongsToWorkspace, HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'mode' => PublicationMode::class,
            'status' => PublicationStatus::class,
            'scheduled_for' => 'datetime',
            'payload' => 'array',
            'attempts' => 'integer',
            'last_attempt_at' => 'datetime',
            'published_at' => 'datetime',
            'metrics' => 'array',
            'metrics_updated_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<ContentItem, $this>
     */
    public function contentItem(): BelongsTo
    {
        return $this->belongsTo(ContentItem::class);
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
    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by_user_id');
    }
}

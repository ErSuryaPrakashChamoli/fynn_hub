<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One click on a link in a marketing email, through FynnHub's signed
 * redirect. Link scanners in some mail systems open links on delivery, so
 * a click is a sign of interest, not proof a person read the message.
 */
#[Fillable(['organization_id', 'workspace_id', 'marketing_message_id', 'url', 'clicked_at'])]
#[WithoutTimestamps]
class MarketingClick extends Model
{
    use BelongsToOrganization, BelongsToWorkspace;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'clicked_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<MarketingMessage, $this>
     */
    public function message(): BelongsTo
    {
        return $this->belongsTo(MarketingMessage::class, 'marketing_message_id');
    }
}

<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Enums\EmailFeedbackType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A bounce or spam complaint the mail system reported for an address.
 */
#[Fillable(['organization_id', 'email_hash', 'type', 'source', 'external_id', 'detail', 'occurred_at', 'marketing_message_id'])]
class EmailFeedbackEvent extends Model
{
    use BelongsToOrganization;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => EmailFeedbackType::class,
            'occurred_at' => 'datetime',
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

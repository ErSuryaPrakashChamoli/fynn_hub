<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use App\Enums\ClientActivityType;
use Database\Factories\ClientActivityFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A call, meeting, email, message or note with a client or a prospect,
 * logged by the agency, with an optional follow-up date. Internal: client
 * users never see activities.
 */
#[Fillable(['organization_id', 'workspace_id', 'prospect_id', 'type', 'subject', 'body', 'occurred_at', 'user_id', 'follow_up_on', 'follow_up_done_at'])]
class ClientActivity extends Model
{
    /** @use HasFactory<ClientActivityFactory> */
    use BelongsToOrganization, BelongsToWorkspace, HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => ClientActivityType::class,
            'occurred_at' => 'datetime',
            'follow_up_on' => 'date',
            'follow_up_done_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Prospect, $this>
     */
    public function prospect(): BelongsTo
    {
        return $this->belongsTo(Prospect::class);
    }
}

<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use App\Concerns\RecordsAuditTrail;
use App\Enums\ListeningTermKind;
use Database\Factories\ListeningTermFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A hashtag, handle or words tracked for a client: its own, or a
 * competitor's when `competitor` names one. Reviews and mentions that
 * contain it are matched to it as they arrive.
 */
#[Fillable(['organization_id', 'workspace_id', 'kind', 'term', 'normalized', 'competitor', 'is_active', 'created_by_user_id'])]
class ListeningTerm extends Model
{
    /** @use HasFactory<ListeningTermFactory> */
    use BelongsToOrganization, BelongsToWorkspace, HasFactory, RecordsAuditTrail;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => ListeningTermKind::class,
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return BelongsToMany<ReputationItem, $this>
     */
    public function items(): BelongsToMany
    {
        return $this->belongsToMany(ReputationItem::class, 'listening_matches')->withTimestamps();
    }

    public function isCompetitors(): bool
    {
        return filled($this->competitor);
    }

    public function pattern(): string
    {
        return $this->kind->pattern($this->normalized);
    }
}

<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use App\Enums\AnalysisKind;
use Database\Factories\AnalysisNoteFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * What the AI made of a set of marketing figures: a draft until a member
 * has checked it against the figures, which are kept as the AI was given
 * them. A note without a workspace covers every client, and is seen only
 * by members who see them all.
 *
 * `figures`: list of {heading, columns, rows}.
 */
#[Fillable(['organization_id', 'workspace_id', 'kind', 'title', 'subject_type', 'subject_id', 'period_from', 'period_until', 'figures', 'body', 'created_by_user_id'])]
class AnalysisNote extends Model
{
    /** @use HasFactory<AnalysisNoteFactory> */
    use BelongsToOrganization, BelongsToWorkspace, HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => AnalysisKind::class,
            'period_from' => 'date',
            'period_until' => 'date',
            'figures' => 'array',
            'checked_at' => 'datetime',
        ];
    }

    public function isChecked(): bool
    {
        return $this->checked_at !== null;
    }

    /**
     * The days its figures cover, or null when they are as of one moment.
     */
    public function periodLabel(): ?string
    {
        return $this->period_from === null || $this->period_until === null
            ? null
            : $this->period_from->format('d M Y').' – '.$this->period_until->format('d M Y');
    }

    /**
     * What it was drafted from: an SEO project, a social account or a
     * custom report; null for paid campaigns.
     *
     * @return MorphTo<Model, $this>
     */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function checkedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_by_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}

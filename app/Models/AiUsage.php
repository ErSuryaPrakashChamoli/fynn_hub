<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Enums\AiOutcome;
use Database\Factories\AiUsageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * One request sent to the AI service, with its outcome and token counts.
 * Kept for the organization's own record of what was sent and what it
 * cost; never edited.
 */
#[Fillable(['organization_id', 'workspace_id', 'user_id', 'purpose', 'subject_type', 'subject_id', 'provider', 'model', 'outcome', 'input_tokens', 'output_tokens', 'error'])]
class AiUsage extends Model
{
    /** @use HasFactory<AiUsageFactory> */
    use BelongsToOrganization, HasFactory;

    /**
     * What each purpose is called on screen.
     *
     * @var array<string, string>
     */
    public const array Purposes = [
        'reputation.reply' => 'Review reply',
        'content.copy' => 'Content copy',
        'client_report.summary' => 'Monthly report summary',
        'content.ideas' => 'Content ideas',
        'analysis.seo' => 'SEO suggestions',
        'analysis.ads' => 'Paid campaign analysis',
        'analysis.posts' => 'Post analysis',
        'analysis.leads' => 'Lead report analysis',
        'report.question' => 'Question about leads',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'outcome' => AiOutcome::class,
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
        ];
    }

    public function purposeLabel(): string
    {
        return self::Purposes[$this->purpose] ?? $this->purpose;
    }

    /**
     * @return BelongsTo<Workspace, $this>
     */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }
}

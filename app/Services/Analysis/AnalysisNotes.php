<?php

namespace App\Services\Analysis;

use App\Models\AnalysisNote;
use App\Models\User;
use App\Services\Ai\AiAssistant;
use App\Services\Ai\AiDraftFailed;
use App\Services\Audit\AuditLogger;
use App\Support\Tenancy\TenantContext;
use Illuminate\Validation\ValidationException;

/**
 * Analysis drafted by the AI from figures FLI worked out. A draft is kept
 * at once, marked unchecked, with the figures it was given; it counts as
 * the team's own only after a member has read it against them, corrected
 * it and saved it.
 */
class AnalysisNotes
{
    public function __construct(private AiAssistant $ai, private AuditLogger $audit) {}

    /**
     * @throws ValidationException
     */
    public function draft(AnalysisFigures $figures, User $actor, ?string $guidance = null): AnalysisNote
    {
        if ($figures->isEmpty()) {
            throw ValidationException::withMessages(['figures' => 'There are no figures to analyse yet.']);
        }

        $subject = $figures->subject ?? $figures->workspace ?? TenantContext::organization();

        try {
            $body = $this->ai->draft($figures->kind->purpose(), AnalysisPrompt::for($figures, mb_substr(trim((string) $guidance), 0, 500)), $subject, $actor);
        } catch (AiDraftFailed $failure) {
            throw ValidationException::withMessages(['body' => $failure->getMessage()]);
        }

        return AnalysisNote::query()->create([
            'workspace_id' => $figures->workspace?->getKey(),
            'kind' => $figures->kind,
            'title' => $figures->title,
            'subject_type' => $figures->subject?->getMorphClass(),
            'subject_id' => $figures->subject?->getKey(),
            'period_from' => $figures->from?->toDateString(),
            'period_until' => $figures->until?->toDateString(),
            'figures' => $figures->tables,
            'body' => $body,
            'created_by_user_id' => $actor->getKey(),
        ]);
    }

    /**
     * Keep the note as the member has it after reading it against its
     * figures.
     *
     * @throws ValidationException
     */
    public function check(AnalysisNote $note, string $title, string $body, User $actor): void
    {
        if (blank($title) || blank($body)) {
            throw ValidationException::withMessages(['body' => 'Write the note, or delete it.']);
        }

        $note->forceFill([
            'title' => mb_substr(trim($title), 0, 200),
            'body' => trim($body),
            'checked_at' => now(),
            'checked_by_user_id' => $actor->getKey(),
        ])->save();

        $this->audit->log('analysis_note.checked', "Analysis \"{$note->title}\" checked", $note, user: $actor);
    }

    public function delete(AnalysisNote $note, User $actor): void
    {
        $note->delete();

        $this->audit->log('analysis_note.deleted', "Analysis \"{$note->title}\" deleted", $note, ['checked' => $note->isChecked()], $actor);
    }
}

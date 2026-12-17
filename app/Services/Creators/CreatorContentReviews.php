<?php

namespace App\Services\Creators;

use App\Enums\CreatorCollaborationStatus;
use App\Enums\CreatorDeliverableStatus;
use App\Enums\CreatorDraftReview;
use App\Enums\CreatorFileKind;
use App\Models\CreatorDeliverable;
use App\Models\CreatorFile;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Content\Scanning\UploadScans;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Drafts creators send for approval. Each draft is a numbered file that
 * waits for review; only the latest can be reviewed, and it is approved
 * only once it has passed its malware scan. Approving it approves the
 * content; asking for changes sends the content back to planned.
 */
class CreatorContentReviews
{
    public function __construct(private AuditLogger $audit, private CreatorFiles $files, private UploadScans $scans) {}

    /**
     * Keep a draft the panel stored for the content and put the content up
     * for review.
     */
    public function submit(CreatorDeliverable $deliverable, string $path, string $fileName, ?string $note, User $actor): CreatorFile
    {
        return $this->files->withUpload($path, function () use ($deliverable, $path, $fileName, $note, $actor): CreatorFile {
            $this->assertOpen($deliverable);

            if (in_array($deliverable->collaboration->status, [CreatorCollaborationStatus::Declined, CreatorCollaborationStatus::Cancelled], true)) {
                throw ValidationException::withMessages(['file' => 'This creator is no longer in the campaign.']);
            }

            return DB::transaction(function () use ($deliverable, $path, $fileName, $note, $actor): CreatorFile {
                $locked = CreatorDeliverable::query()->whereKey($deliverable->getKey())->lockForUpdate()->firstOrFail();

                if (! in_array($locked->status, [CreatorDeliverableStatus::Planned, CreatorDeliverableStatus::Submitted, CreatorDeliverableStatus::Approved], true)) {
                    throw ValidationException::withMessages(['file' => "Drafts are sent for content that is planned or in review, not {$locked->status->getLabel()} content."]);
                }

                $version = (int) $locked->drafts()->max('version') + 1;
                $draft = $this->files->record(CreatorFileKind::Draft, ['workspace_id' => $locked->workspace_id, 'creator_deliverable_id' => $locked->getKey()], $path, $fileName, $note, $actor, $version);
                $draft->forceFill(['review_status' => CreatorDraftReview::Pending])->save();

                $locked->forceFill(['status' => CreatorDeliverableStatus::Submitted])->save();
                $this->audit->log('creator_campaign.draft_submitted', "Draft {$version} of \"{$locked->title}\" sent for review", $locked, ['draft' => $draft->getKey(), 'version' => $version], $actor);
                $deliverable->setRawAttributes($locked->getAttributes(), true);

                return $draft;
            });
        });
    }

    /**
     * Approve the latest draft, or send it back with the changes wanted.
     */
    public function review(CreatorFile $draft, bool $approve, ?string $note, User $actor): CreatorFile
    {
        $deliverable = $draft->deliverable;

        if ($draft->kind !== CreatorFileKind::Draft || $deliverable === null) {
            throw ValidationException::withMessages(['review' => 'Only drafts of content are reviewed.']);
        }

        $this->assertOpen($deliverable);

        if (! $approve && blank($note)) {
            throw ValidationException::withMessages(['review_note' => 'Say what the creator should change.']);
        }

        return DB::transaction(function () use ($draft, $deliverable, $approve, $note, $actor): CreatorFile {
            $locked = CreatorDeliverable::query()->whereKey($deliverable->getKey())->lockForUpdate()->firstOrFail();
            $current = CreatorFile::query()->whereKey($draft->getKey())->lockForUpdate()->firstOrFail();

            if ($current->version !== (int) $locked->drafts()->max('version')) {
                throw ValidationException::withMessages(['review' => 'A newer draft was sent. Review that one.']);
            }

            if ($current->review_status !== CreatorDraftReview::Pending || $locked->status !== CreatorDeliverableStatus::Submitted) {
                throw ValidationException::withMessages(['review' => 'This draft has already been reviewed.']);
            }

            if ($approve) {
                $this->scans->ensureUsable($current);
            }

            $current->forceFill([
                'review_status' => $approve ? CreatorDraftReview::Approved : CreatorDraftReview::ChangesRequested,
                'review_note' => filled($note) ? mb_substr(trim((string) $note), 0, 1000) : null,
                'reviewed_by_user_id' => $actor->getKey(),
                'reviewed_at' => now(),
            ])->save();
            $locked->forceFill(['status' => $approve ? CreatorDeliverableStatus::Approved : CreatorDeliverableStatus::Planned])->save();

            $this->audit->log(
                $approve ? 'creator_campaign.draft_approved' : 'creator_campaign.draft_changes_requested',
                "Draft {$current->version} of \"{$locked->title}\" ".($approve ? 'approved' : 'sent back for changes'),
                $locked,
                ['draft' => $current->getKey(), 'version' => $current->version, 'note' => $current->review_note],
                $actor,
            );
            $draft->setRawAttributes($current->getAttributes(), true);
            $deliverable->setRawAttributes($locked->getAttributes(), true);

            return $draft;
        });
    }

    private function assertOpen(CreatorDeliverable $deliverable): void
    {
        $campaign = $deliverable->collaboration->campaign;

        if (! $campaign->status->isOpen()) {
            throw ValidationException::withMessages(['campaign' => "This campaign is {$campaign->status->getLabel()}. Reopen it to make changes."]);
        }
    }
}

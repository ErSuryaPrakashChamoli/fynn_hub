<?php

namespace App\Services\Content;

use App\Enums\ContentStage;
use App\Enums\Permission;
use App\Enums\ReviewDecision;
use App\Enums\ReviewStage;
use App\Enums\UserRole;
use App\Enums\WorkflowTrigger;
use App\Models\Asset;
use App\Models\Brand;
use App\Models\ContentItem;
use App\Models\ContentVersion;
use App\Models\Deliverable;
use App\Models\Membership;
use App\Models\User;
use App\Notifications\ContentNotification;
use App\Services\Ai\AiAssistant;
use App\Services\Ai\AiDraftFailed;
use App\Services\Audit\AuditLogger;
use App\Services\Delivery\DeliveryTracker;
use App\Services\Marketing\Workflows\WorkflowSubjects;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * Moves content from idea to approval. A draft goes to review only once
 * every production task is done or cancelled. Each submission for review is
 * kept as an unchanged version with the assets it used; internal review
 * comes first, then the client's (unless the item does not need it). Every
 * decision is recorded with its comment, every move is audited, and the
 * linked deliverable follows: in progress when production starts,
 * delivered when the content is approved.
 */
class ContentWorkflow
{
    public function __construct(private AuditLogger $audit, private DeliveryTracker $tracker, private AiAssistant $ai, private WorkflowSubjects $workflows) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, User $actor): ContentItem
    {
        $workspaceId = (int) ($data['workspace_id'] ?? 0);

        if (filled($data['brand_id'] ?? null) && ! Brand::query()->whereKey($data['brand_id'])->where('workspace_id', $workspaceId)->exists()) {
            throw ValidationException::withMessages(['brand_id' => 'Choose a brand of this client.']);
        }

        if (filled($data['deliverable_id'] ?? null) && ! Deliverable::query()->whereKey($data['deliverable_id'])->where('workspace_id', $workspaceId)->exists()) {
            throw ValidationException::withMessages(['deliverable_id' => 'Choose a deliverable of this client.']);
        }

        foreach (['assigned_to_user_id', 'reviewer_user_id'] as $field) {
            $this->assertTeamMember($data[$field] ?? null, $field);
        }

        return ContentItem::query()->create([
            ...Arr::only($data, ['workspace_id', 'brand_id', 'deliverable_id', 'title', 'format', 'objective', 'brief', 'platforms', 'planned_publish_on', 'due_on', 'assigned_to_user_id', 'reviewer_user_id', 'requires_client_approval']),
            'stage' => filled($data['brief'] ?? null) ? ContentStage::Briefed : ContentStage::Idea,
            'created_by_user_id' => $actor->getKey(),
        ]);
    }

    /**
     * Change the people on an item. Both must work on content.
     */
    public function assign(ContentItem $item, ?int $assigneeId, ?int $reviewerId, User $actor): void
    {
        $this->assertTeamMember($assigneeId, 'assigned_to_user_id');
        $this->assertTeamMember($reviewerId, 'reviewer_user_id');

        $item->forceFill(['assigned_to_user_id' => $assigneeId, 'reviewer_user_id' => $reviewerId])->save();

        $assignee = $item->assignee;

        if ($assignee !== null && ! $assignee->is($actor)) {
            $this->notify(collect([$assignee]), $item, 'Content assigned to you', null, $actor);
        }
    }

    public function startProduction(ContentItem $item, User $actor): void
    {
        DB::transaction(function () use ($item, $actor): void {
            $this->transition($item, [ContentStage::Idea, ContentStage::Briefed], ContentStage::InProduction, $actor);

            if ($item->deliverable !== null) {
                $this->tracker->startFromContent($item->deliverable, $actor);
            }
        });
    }

    /**
     * Copy suggested by the AI for the next submission. Nothing is saved:
     * the member edits the suggestion and submits it like any draft, and it
     * goes through review.
     */
    public function suggestCopy(ContentItem $item, User $actor, ?string $guidance = null): string
    {
        if (! $item->stage->canSubmit()) {
            throw ValidationException::withMessages(['body' => 'Copy can be suggested only while the content is in production or back for changes.']);
        }

        try {
            return trim($this->ai->draft('content.copy', CopyPrompt::for($item, mb_substr(trim((string) $guidance), 0, 500)), $item, $actor));
        } catch (AiDraftFailed $failure) {
            throw ValidationException::withMessages(['body' => $failure->getMessage()]);
        }
    }

    /**
     * Submit the draft for internal review as a new version.
     *
     * @param  list<int|string>  $assetIds
     */
    public function submit(ContentItem $item, User $actor, ?string $body, array $assetIds, ?string $notes = null): ContentVersion
    {
        $assetIds = array_values(array_unique(array_map(intval(...), $assetIds)));
        $body = filled($body) ? mb_substr((string) $body, 0, 20000) : null;

        if ($body === null && $assetIds === []) {
            throw ValidationException::withMessages(['body' => 'Add the copy or at least one asset.']);
        }

        if ($assetIds !== [] && Asset::query()->whereKey($assetIds)->where('workspace_id', $item->workspace_id)->usable()->count() !== count($assetIds)) {
            throw ValidationException::withMessages(['asset_ids' => 'Use only this client\'s assets that passed the malware scan and whose usage rights have not expired.']);
        }

        $version = DB::transaction(function () use ($item, $actor, $body, $assetIds, $notes): ContentVersion {
            $this->assertProductionFinished($item);

            $locked = $this->transition($item, [ContentStage::InProduction, ContentStage::ChangesRequested], ContentStage::InternalReview, $actor, [
                'body' => $body,
                'asset_ids' => $assetIds,
                'current_version' => $item->current_version + 1,
            ]);

            return $locked->versions()->create([
                'organization_id' => $locked->organization_id,
                'number' => $locked->current_version,
                'body' => $body,
                'asset_ids' => $assetIds,
                'notes' => filled($notes) ? mb_substr((string) $notes, 0, 1000) : null,
                'created_by_user_id' => $actor->getKey(),
            ]);
        });

        $this->notify($this->reviewers($item), $item, "Version {$version->number} ready for review", $notes, $actor);

        return $version;
    }

    /**
     * The agency's own review. Approval sends the content to the client,
     * or approves it outright when the item needs no client approval.
     */
    public function reviewInternally(ContentItem $item, User $actor, ReviewDecision $decision, ?string $comment = null): void
    {
        if (! $actor->hasPermission(Permission::ApproveContent)) {
            throw ValidationException::withMessages(['decision' => 'You cannot review content internally.']);
        }

        $this->requireCommentForChanges($decision, $comment);

        $to = match (true) {
            $decision === ReviewDecision::ChangesRequested => ContentStage::ChangesRequested,
            $item->requires_client_approval => ContentStage::ClientReview,
            default => ContentStage::Approved,
        };

        DB::transaction(function () use ($item, $actor, $decision, $comment, $to): void {
            $this->transition($item, [ContentStage::InternalReview], $to, $actor, $to === ContentStage::Approved ? $this->approval($actor) : []);
            $this->recordReview($item, ReviewStage::Internal, $decision, $comment, $actor);

            if ($to === ContentStage::Approved) {
                $this->deliver($item, $actor);
            }
        });

        if ($to === ContentStage::Approved) {
            $this->workflows->fire($item, WorkflowTrigger::ContentApproved);
        }

        match ($to) {
            ContentStage::ClientReview => $this->notify($this->clientUsers($item), $item, 'Content ready for your approval', null, $actor),
            ContentStage::ChangesRequested => $this->notify($this->makers($item), $item, 'Changes requested', $comment, $actor),
            default => $this->notify($this->makers($item), $item, 'Content approved', $comment, $actor),
        };
    }

    /**
     * The client's review, by a client user of the workspace or by the
     * agency on the client's behalf.
     */
    public function reviewAsClient(ContentItem $item, User $actor, ReviewDecision $decision, ?string $comment = null): void
    {
        $isClient = $this->isClientOf($actor, $item);

        if (! $isClient && ! $actor->hasPermission(Permission::ApproveContent)) {
            throw ValidationException::withMessages(['decision' => 'Only the client or a content approver can give the client\'s decision.']);
        }

        $this->requireCommentForChanges($decision, $comment);
        $to = $decision === ReviewDecision::Approved ? ContentStage::Approved : ContentStage::ChangesRequested;

        DB::transaction(function () use ($item, $actor, $decision, $comment, $to): void {
            $this->transition($item, [ContentStage::ClientReview], $to, $actor, $to === ContentStage::Approved ? $this->approval($actor) : []);
            $this->recordReview($item, ReviewStage::Client, $decision, $comment, $actor);

            if ($to === ContentStage::Approved) {
                $this->deliver($item, $actor);
            }
        });

        if ($to === ContentStage::Approved) {
            $this->workflows->fire($item, WorkflowTrigger::ContentApproved);
        }

        $this->notify(
            $this->makers($item)->merge($this->reviewers($item))->unique('id')->values(),
            $item,
            $to === ContentStage::Approved ? 'Approved by the client' : 'Client asked for changes',
            $comment,
            $actor,
        );
    }

    public function archive(ContentItem $item, User $actor): void
    {
        $this->transition($item, [...ContentStage::active(), ContentStage::Approved], ContentStage::Archived, $actor);
    }

    public function restore(ContentItem $item, User $actor): void
    {
        $this->transition($item, [ContentStage::Archived], $item->current_version > 0 ? ContentStage::InProduction : ContentStage::Idea, $actor);
    }

    public function isClientOf(User $user, ContentItem $item): bool
    {
        return $user->hasPermission(Permission::UseClientPortal)
            && in_array($item->workspace_id, $user->currentMembership()?->visibleWorkspaceIds() ?? [], true);
    }

    /**
     * @param  list<ContentStage>  $from
     * @param  array<string, mixed>  $attributes
     */
    private function transition(ContentItem $item, array $from, ContentStage $to, User $actor, array $attributes = []): ContentItem
    {
        return DB::transaction(function () use ($item, $from, $to, $actor, $attributes): ContentItem {
            $locked = ContentItem::query()->lockForUpdate()->findOrFail($item->getKey());
            $current = $locked->stage;

            if (! in_array($current, $from, true)) {
                throw ValidationException::withMessages(['stage' => "Content in {$current->getLabel()} cannot move to {$to->getLabel()}."]);
            }

            $locked->forceFill(['stage' => $to, ...$attributes])->save();
            $item->setRawAttributes($locked->getAttributes(), true);

            $this->audit->log('content.stage_changed', "\"{$locked->title}\" is now {$to->getLabel()}", $locked, ['from' => $current->value, 'to' => $to->value], $actor);

            return $locked;
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function approval(User $actor): array
    {
        return ['approved_at' => now(), 'approved_by_user_id' => $actor->getKey()];
    }

    private function deliver(ContentItem $item, User $actor): void
    {
        if ($item->deliverable !== null) {
            $this->tracker->deliverFromContent($item->deliverable, $actor);
        }
    }

    private function recordReview(ContentItem $item, ReviewStage $stage, ReviewDecision $decision, ?string $comment, User $actor): void
    {
        $item->reviews()->create([
            'organization_id' => $item->organization_id,
            'version_number' => $item->current_version,
            'stage' => $stage,
            'decision' => $decision,
            'comment' => filled($comment) ? mb_substr((string) $comment, 0, 5000) : null,
            'user_id' => $actor->getKey(),
        ]);
    }

    /**
     * Lock the item, so no task can reopen meanwhile, and refuse while any
     * of its production tasks is open.
     */
    private function assertProductionFinished(ContentItem $item): void
    {
        ContentItem::query()->lockForUpdate()->findOrFail($item->getKey());

        $open = $item->tasks()->open()->get();

        if ($open->isNotEmpty()) {
            $count = $open->count();

            throw ValidationException::withMessages(['body' => ($count === 1 ? '1 production task is' : "{$count} production tasks are").' still open ('.$open->map->label()->implode(', ').'). Finish or cancel '.($count === 1 ? 'it' : 'them').' before submitting.']);
        }
    }

    private function requireCommentForChanges(ReviewDecision $decision, ?string $comment): void
    {
        if ($decision === ReviewDecision::ChangesRequested && blank($comment)) {
            throw ValidationException::withMessages(['comment' => 'Say what should change.']);
        }
    }

    private function assertTeamMember(mixed $userId, string $field): void
    {
        if (blank($userId)) {
            return;
        }

        $user = User::query()->find($userId);

        if ($user === null || $user->is_active === false || ! $user->hasPermission(Permission::ViewContent)) {
            throw ValidationException::withMessages([$field => 'Choose a member of the content team.']);
        }
    }

    /**
     * The reviewer, or the client's account manager when none is set.
     *
     * @return Collection<int, User>
     */
    private function reviewers(ContentItem $item): Collection
    {
        return $this->active(collect([$item->reviewer ?? $item->workspace?->accountManager]));
    }

    /**
     * The person producing the content and whoever created the item.
     *
     * @return Collection<int, User>
     */
    private function makers(ContentItem $item): Collection
    {
        return $this->active(collect([$item->assignee, User::query()->find($item->created_by_user_id)]));
    }

    /**
     * @return Collection<int, User>
     */
    private function clientUsers(ContentItem $item): Collection
    {
        return Membership::query()
            ->where('organization_id', $item->organization_id)
            ->where('role', UserRole::Client)
            ->where('is_active', true)
            ->whereHas('workspaces', fn ($query) => $query->whereKey($item->workspace_id))
            ->with('user')
            ->get()
            ->map(fn (Membership $membership): ?User => $membership->user)
            ->filter(fn (?User $user): bool => $user !== null && $user->is_active !== false)
            ->values();
    }

    /**
     * @param  Collection<int, User|null>  $users
     * @return Collection<int, User>
     */
    private function active(Collection $users): Collection
    {
        return $users
            ->filter(fn (?User $user): bool => $user !== null && $user->is_active !== false && $user->currentMembership() !== null)
            ->unique('id')
            ->values();
    }

    /**
     * @param  Collection<int, User>  $recipients
     */
    private function notify(Collection $recipients, ContentItem $item, string $headline, ?string $detail, User $actor): void
    {
        $recipients = $recipients->reject(fn (User $user): bool => $user->is($actor));

        if ($recipients->isEmpty()) {
            return;
        }

        $url = route('filament.admin.resources.content-items.view', ['tenant' => $item->organization?->slug, 'record' => $item->getKey()]);

        Notification::send($recipients, new ContentNotification($item, $headline, $detail === null ? null : mb_substr($detail, 0, 1000), $url));
    }
}

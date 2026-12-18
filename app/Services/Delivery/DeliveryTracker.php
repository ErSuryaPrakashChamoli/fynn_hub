<?php

namespace App\Services\Delivery;

use App\Enums\DeliverableStatus;
use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\Deliverable;
use App\Models\Membership;
use App\Models\User;
use App\Notifications\DeliverableNotification;
use App\Services\Audit\AuditLogger;
use App\Support\Tenancy\TenantContext;
use App\Support\WorkingDays;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * Moves deliverables through their life: assigned, in progress, completed
 * (awaiting the client's approval), approved, published; revisions send
 * work back, due again within the agreement's turnaround, and are counted
 * against its revision limit. The
 * client hears when work is ready to approve; the team hears when the
 * client approves or asks for changes.
 */
class DeliveryTracker
{
    public function __construct(private AuditLogger $audit) {}

    public function assign(Deliverable $deliverable, ?User $assignee, User $actor): void
    {
        if ($assignee !== null && ! $this->isTeamMember($assignee)) {
            throw ValidationException::withMessages(['assigned_to_user_id' => 'Assign the work to a member of the delivery team.']);
        }

        $status = match (true) {
            $assignee !== null && $deliverable->status === DeliverableStatus::Planned => DeliverableStatus::Assigned,
            $assignee === null && $deliverable->status === DeliverableStatus::Assigned => DeliverableStatus::Planned,
            default => $deliverable->status,
        };

        $deliverable->forceFill(['assigned_to_user_id' => $assignee?->getKey(), 'status' => $status])->save();
        $this->audit->log('deliverable.assigned', "\"{$deliverable->title}\" assigned to ".($assignee?->name ?? 'nobody'), $deliverable, ['assigned_to_user_id' => $assignee?->getKey()], $actor);

        if ($assignee !== null && ! $assignee->is($actor)) {
            $this->notify(collect([$assignee]), $deliverable, 'Work assigned to you', null, $actor);
        }
    }

    public function start(Deliverable $deliverable, User $actor): void
    {
        $this->transition($deliverable, DeliverableStatus::InProgress, $actor);
    }

    /**
     * Finished work goes to the client for approval.
     */
    public function complete(Deliverable $deliverable, User $actor): void
    {
        $this->transition($deliverable, DeliverableStatus::Completed, $actor, ['completed_at' => now()]);
        $this->notify($this->clientUsers($deliverable), $deliverable, 'Ready for your approval', null, $actor);
    }

    /**
     * Approve completed work, as the client or on the client's behalf.
     */
    public function approve(Deliverable $deliverable, User $actor): void
    {
        $this->transition($deliverable, DeliverableStatus::Approved, $actor, ['approved_at' => now(), 'approved_by_user_id' => $actor->getKey()]);

        if ($this->isClient($actor)) {
            $this->notify($this->teamRecipients($deliverable), $deliverable, 'Approved by the client', null, $actor);
        }
    }

    /**
     * Send completed or approved work back for changes.
     *
     * @return bool Whether this revision goes beyond the agreement's limit
     *              (usually an extra charge).
     */
    public function requestRevision(Deliverable $deliverable, User $actor, string $feedback): bool
    {
        if (! in_array($deliverable->status, [DeliverableStatus::Completed, DeliverableStatus::Approved], true)) {
            throw ValidationException::withMessages(['feedback' => 'Only completed or approved work can be revised.']);
        }

        $revisions = $deliverable->revision_count + 1;
        $limit = $deliverable->agreement?->revision_limit;
        $beyondLimit = $limit !== null && $revisions > $limit;
        $turnaround = $deliverable->agreement?->turnaround_days;

        $this->transition($deliverable, DeliverableStatus::InProgress, $actor, [
            ...($turnaround === null ? [] : ['due_on' => WorkingDays::add(CarbonImmutable::today(TenantContext::timezone()), $turnaround, TenantContext::organization())->toDateString()]),
            'revision_count' => $revisions,
            'last_feedback' => mb_substr($feedback, 0, 5000),
            'completed_at' => null,
            'approved_at' => null,
            'approved_by_user_id' => null,
        ], ['revision' => $revisions, 'beyond_limit' => $beyondLimit]);

        $headline = $this->isClient($actor) ? 'Client asked for changes' : 'Changes requested';
        $this->notify($this->teamRecipients($deliverable), $deliverable, $beyondLimit ? $headline.' (beyond the revision limit)' : $headline, $feedback, $actor);

        return $beyondLimit;
    }

    public function publish(Deliverable $deliverable, User $actor, ?string $url = null): void
    {
        $this->transition($deliverable, DeliverableStatus::Published, $actor, ['published_at' => now(), 'published_url' => filled($url) ? $url : null]);
    }

    public function cancel(Deliverable $deliverable, User $actor, string $reason): void
    {
        $this->transition($deliverable, DeliverableStatus::Cancelled, $actor, ['cancelled_at' => now(), 'cancel_reason' => mb_substr($reason, 0, 500)], ['reason' => $reason]);
    }

    public function restore(Deliverable $deliverable, User $actor): void
    {
        $this->transition($deliverable, $deliverable->assigned_to_user_id === null ? DeliverableStatus::Planned : DeliverableStatus::Assigned, $actor, ['cancelled_at' => null, 'cancel_reason' => null]);
    }

    /**
     * Production of the deliverable's content started: it is in progress.
     */
    public function startFromContent(Deliverable $deliverable, User $actor): void
    {
        if (in_array($deliverable->status, [DeliverableStatus::Planned, DeliverableStatus::Assigned], true)) {
            $this->transition($deliverable, DeliverableStatus::InProgress, $actor, [], ['via' => 'content']);
        }
    }

    /**
     * The deliverable's content was approved: the deliverable is delivered
     * through the normal workflow, without asking the client a second time.
     */
    public function deliverFromContent(Deliverable $deliverable, User $actor): void
    {
        if (in_array($deliverable->status, [DeliverableStatus::Planned, DeliverableStatus::Assigned], true)) {
            $this->transition($deliverable, DeliverableStatus::InProgress, $actor, [], ['via' => 'content']);
        }

        if ($deliverable->status === DeliverableStatus::InProgress) {
            $this->transition($deliverable, DeliverableStatus::Completed, $actor, ['completed_at' => now()], ['via' => 'content']);
        }

        if ($deliverable->status === DeliverableStatus::Completed) {
            $this->transition($deliverable, DeliverableStatus::Approved, $actor, ['approved_at' => now(), 'approved_by_user_id' => $actor->getKey()], ['via' => 'content']);
        }
    }

    public function isClient(User $user): bool
    {
        return $user->hasPermission(Permission::UseClientPortal);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $properties
     */
    private function transition(Deliverable $deliverable, DeliverableStatus $to, User $actor, array $attributes = [], array $properties = []): void
    {
        DB::transaction(function () use ($deliverable, $to, $actor, $attributes, $properties): void {
            $locked = Deliverable::query()->lockForUpdate()->findOrFail($deliverable->getKey());
            $from = $locked->status;

            if (! $from->canMoveTo($to) && ! ($to === DeliverableStatus::Assigned && $from === DeliverableStatus::Cancelled)) {
                throw ValidationException::withMessages(['status' => "Work that is {$from->getLabel()} cannot become {$to->getLabel()}."]);
            }

            $locked->forceFill(['status' => $to, ...$attributes])->save();
            $deliverable->setRawAttributes($locked->getAttributes(), true);

            $this->audit->log('deliverable.status_changed', "\"{$locked->title}\" is now {$to->getLabel()}", $locked, ['from' => $from->value, 'to' => $to->value, ...$properties], $actor);
        });
    }

    /**
     * An active member of this organization who works on delivery (not a
     * client user).
     */
    private function isTeamMember(User $user): bool
    {
        return $user->is_active !== false && $user->hasPermission(Permission::ViewDelivery);
    }

    /**
     * The assignee and the client's account manager, while active members.
     *
     * @return Collection<int, User>
     */
    private function teamRecipients(Deliverable $deliverable): Collection
    {
        return collect([$deliverable->assignee, $deliverable->workspace?->accountManager])
            ->filter(fn (?User $user): bool => $user !== null && $user->is_active !== false && $user->currentMembership() !== null)
            ->unique('id')
            ->values();
    }

    /**
     * The client users of the deliverable's workspace.
     *
     * @return Collection<int, User>
     */
    private function clientUsers(Deliverable $deliverable): Collection
    {
        return Membership::query()
            ->where('organization_id', $deliverable->organization_id)
            ->where('role', UserRole::Client)
            ->where('is_active', true)
            ->whereHas('workspaces', fn ($query) => $query->whereKey($deliverable->workspace_id))
            ->with('user')
            ->get()
            ->map(fn (Membership $membership): ?User => $membership->user)
            ->filter(fn (?User $user): bool => $user !== null && $user->is_active !== false)
            ->values();
    }

    /**
     * @param  Collection<int, User>  $recipients
     */
    private function notify(Collection $recipients, Deliverable $deliverable, string $headline, ?string $detail, User $actor): void
    {
        $recipients = $recipients->reject(fn (User $user): bool => $user->is($actor));

        if ($recipients->isEmpty()) {
            return;
        }

        $url = route('filament.admin.resources.deliverables.view', ['tenant' => $deliverable->organization?->slug, 'record' => $deliverable->getKey()]);

        Notification::send($recipients, new DeliverableNotification($deliverable, $headline, $detail === null ? null : mb_substr($detail, 0, 1000), $url));
    }
}

<?php

namespace App\Services\Finance;

use App\Models\Deliverable;
use App\Models\Membership;
use App\Models\Project;
use App\Models\TimeEntry;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Audit\AuditLogger;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Members' time: logged per day, for a client they can see (optionally on
 * one of its deliverables) or for the organization itself, never more
 * than 24 hours a day or for a day still to come. Each entry keeps the
 * member's cost rate at the time, so costs do not move when rates change.
 */
class TimeTracker
{
    /**
     * Weekly hours assumed for a member whose capacity is not set.
     */
    public const DefaultWeeklyHours = 40;

    public function __construct(private AuditLogger $audit) {}

    /**
     * Logs new time for the member, or changes an entry of theirs.
     *
     * @param  array{workspace_id?: mixed, deliverable_id?: mixed, project_id?: mixed, worked_on: mixed, minutes: mixed, description?: ?string, billable?: mixed}  $data
     */
    public function log(User $member, array $data, ?TimeEntry $entry = null): TimeEntry
    {
        $minutes = (int) $data['minutes'];

        if ($minutes < 1 || $minutes > 1440) {
            throw ValidationException::withMessages(['minutes' => 'Enter between 1 minute and 24 hours.']);
        }

        $timezone = TenantContext::timezone();
        $day = CarbonImmutable::parse(substr((string) $data['worked_on'], 0, 10), $timezone);

        if ($day->toDateString() > CarbonImmutable::today($timezone)->toDateString()) {
            throw ValidationException::withMessages(['worked_on' => 'Time cannot be logged for a day still to come.']);
        }

        $membership = $this->membership($member);

        if ($membership === null) {
            throw ValidationException::withMessages(['user_id' => 'Only members of the organization log time.']);
        }

        $workspaceId = filled($data['workspace_id'] ?? null) ? (int) $data['workspace_id'] : null;
        $deliverableId = $workspaceId !== null && filled($data['deliverable_id'] ?? null) ? (int) $data['deliverable_id'] : null;
        $projectId = $workspaceId !== null && filled($data['project_id'] ?? null) ? (int) $data['project_id'] : null;
        $visible = $membership->visibleWorkspaceIds();

        if ($workspaceId !== null && (($visible !== null && ! in_array($workspaceId, $visible, true)) || ! Workspace::query()->whereKey($workspaceId)->exists())) {
            throw ValidationException::withMessages(['workspace_id' => 'Choose one of your clients.']);
        }

        if ($deliverableId !== null && ! Deliverable::query()->whereKey($deliverableId)->where('workspace_id', $workspaceId)->exists()) {
            throw ValidationException::withMessages(['deliverable_id' => 'Choose one of this client\'s deliverables.']);
        }

        if ($projectId !== null && ! Project::query()->whereKey($projectId)->where('workspace_id', $workspaceId)->exists()) {
            throw ValidationException::withMessages(['project_id' => 'Choose one of this client\'s projects.']);
        }

        return DB::transaction(function () use ($member, $membership, $entry, $day, $minutes, $workspaceId, $deliverableId, $projectId, $data): TimeEntry {
            Membership::query()->whereKey($membership->getKey())->lockForUpdate()->first();

            $logged = (int) TimeEntry::query()
                ->where('user_id', $member->getKey())
                ->whereDate('worked_on', $day->toDateString())
                ->when($entry !== null, fn ($query) => $query->whereKeyNot($entry->getKey()))
                ->sum('minutes');

            if ($logged + $minutes > 1440) {
                throw ValidationException::withMessages(['minutes' => 'That would make more than 24 hours on '.$day->format('d M Y').'.']);
            }

            $record = $entry ?? new TimeEntry([
                'user_id' => $member->getKey(),
                'hourly_cost' => $membership->hourly_cost,
                'cost_currency' => $membership->hourly_cost === null ? null : BillingProfile::for(TenantContext::organization())->currency,
            ]);

            $record->fill([
                'workspace_id' => $workspaceId,
                'deliverable_id' => $deliverableId,
                'project_id' => $projectId,
                'worked_on' => $day->toDateString(),
                'minutes' => $minutes,
                'description' => filled($data['description'] ?? null) ? mb_substr(trim((string) $data['description']), 0, 500) : null,
                'billable' => $workspaceId !== null && (bool) ($data['billable'] ?? true),
            ])->save();

            return $record;
        });
    }

    /**
     * Gives the member's entries that have no cost rate the rate they have
     * now, for time logged before their rate was set.
     *
     * @return int the entries costed
     */
    public function costUncosted(Membership $membership, User $actor): int
    {
        if ($membership->hourly_cost === null) {
            throw ValidationException::withMessages(['hourly_cost' => 'Set the member\'s cost rate first.']);
        }

        $costed = TimeEntry::query()
            ->where('user_id', $membership->user_id)
            ->whereNull('hourly_cost')
            ->update([
                'hourly_cost' => $membership->hourly_cost,
                'cost_currency' => BillingProfile::for(TenantContext::organization())->currency,
            ]);

        if ($costed > 0) {
            $this->audit->log('time.costed', "{$costed} time entries of {$membership->user?->name} given their current cost rate", $membership, ['entries' => $costed], $actor);
        }

        return $costed;
    }

    /**
     * The member's active membership of the current organization.
     */
    public function membership(User $member): ?Membership
    {
        return Membership::query()
            ->where('organization_id', TenantContext::id())
            ->where('user_id', $member->getKey())
            ->where('is_active', true)
            ->first();
    }
}

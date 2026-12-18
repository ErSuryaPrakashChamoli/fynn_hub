<?php

namespace App\Services\Clients;

use App\Enums\AgreementStatus;
use App\Enums\AlertSeverity;
use App\Enums\Permission;
use App\Enums\RequestCategory;
use App\Enums\RequestPriority;
use App\Enums\RequestStatus;
use App\Enums\UserRole;
use App\Models\ClientRequest;
use App\Models\ClientRequestComment;
use App\Models\Membership;
use App\Models\ServiceAgreement;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\ClientRequestNotification;
use App\Services\Audit\AuditLogger;
use App\Services\Monitoring\AlertManager;
use App\Support\Tenancy\TenantContext;
use App\Support\WorkingDays;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * Handles client requests from the portal and the agency side: raising,
 * the conversation, assignment, status, escalation. Due times follow the
 * priority's resolution target, brought forward for changes and new work to
 * the agreed turnaround; the first answer is due within the shortest
 * response time agreed in the client's active service agreements, if any.
 * The agency hears about client activity and the client hears about the
 * agency's answers; internal notes stay internal.
 */
class ClientRequestDesk
{
    public function __construct(private AuditLogger $audit, private AlertManager $alerts) {}

    /**
     * @param  array{category: RequestCategory|string, subject: string, description: string, priority?: RequestPriority|string|null}  $data
     */
    public function raise(Workspace $workspace, array $data, User $user): ClientRequest
    {
        $priority = $this->enum(RequestPriority::class, $data['priority'] ?? null) ?? RequestPriority::Normal;

        $request = ClientRequest::query()->create([
            'workspace_id' => $workspace->getKey(),
            'category' => $this->enum(RequestCategory::class, $data['category']),
            'subject' => $data['subject'],
            'description' => $data['description'],
            'priority' => $priority,
            'status' => RequestStatus::Open,
            'raised_by_user_id' => $user->getKey(),
            'assigned_to_user_id' => $this->activeMember($workspace->accountManager)?->getKey(),
            'due_at' => $this->resolutionDeadline($workspace, $this->enum(RequestCategory::class, $data['category']), $priority),
            'respond_by_at' => $this->responseDeadline($workspace),
        ]);

        $this->audit->log('client_request.raised', "Request {$request->reference()} raised for {$workspace->name}", $request, ['priority' => $priority->value], $user);

        if ($this->isClient($user)) {
            $this->notify($this->agencyRecipients($request), $request, 'New request from '.$workspace->name, null, $user);
        }

        return $request;
    }

    public function comment(ClientRequest $request, User $user, string $body, bool $internal = false): ClientRequestComment
    {
        $fromClient = $this->isClient($user);
        $internal = $internal && ! $fromClient;

        if (! $request->status->isOpen() && $request->status !== RequestStatus::Resolved) {
            throw ValidationException::withMessages(['body' => 'This request is closed. Raise a new request instead.']);
        }

        return DB::transaction(function () use ($request, $user, $body, $internal, $fromClient): ClientRequestComment {
            $comment = $request->comments()->create(['user_id' => $user->getKey(), 'body' => $body, 'is_internal' => $internal]);

            if ($fromClient && in_array($request->status, [RequestStatus::WaitingOnClient, RequestStatus::Resolved], true)) {
                $this->reopenAfterClientReply($request);
            }

            if (! $fromClient && ! $internal && $request->first_response_at === null) {
                $request->forceFill(['first_response_at' => now()])->save();
            }

            if ($fromClient) {
                $this->notify($this->agencyRecipients($request), $request, 'Client replied', $body, $user);
            } elseif (! $internal) {
                $this->notify($this->clientRecipients($request), $request, 'New reply from your agency', $body, $user);
            }

            return $comment;
        });
    }

    public function assign(ClientRequest $request, ?User $assignee, User $actor): void
    {
        if ($assignee !== null && ($this->activeMember($assignee) === null || ! $this->isAgency($assignee))) {
            throw ValidationException::withMessages(['assigned_to_user_id' => 'Assign the request to a team member who handles requests.']);
        }

        $request->forceFill(['assigned_to_user_id' => $assignee?->getKey()])->save();
        $this->audit->log('client_request.assigned', "Request {$request->reference()} assigned to ".($assignee?->name ?? 'nobody'), $request, ['assigned_to_user_id' => $assignee?->getKey()], $actor);

        if ($assignee !== null && ! $assignee->is($actor)) {
            $this->notify(collect([$assignee]), $request, 'Request assigned to you', null, $actor);
        }
    }

    /**
     * Change the status as the agency. Resolving or closing also clears any
     * escalation alert.
     */
    public function changeStatus(ClientRequest $request, RequestStatus $status, User $actor, ?string $note = null): void
    {
        if ($request->status === $status) {
            return;
        }

        DB::transaction(function () use ($request, $status, $actor, $note): void {
            $from = $request->status;

            $request->forceFill([
                'status' => $status,
                'first_response_at' => $request->first_response_at ?? now(),
                'resolved_at' => match ($status) {
                    RequestStatus::Resolved => now(),
                    RequestStatus::Closed => $request->resolved_at ?? now(),
                    default => null,
                },
                'closed_at' => $status === RequestStatus::Closed ? now() : null,
            ])->save();

            if (filled($note)) {
                $request->comments()->create(['user_id' => $actor->getKey(), 'body' => $note, 'is_internal' => false]);
            }

            if (! $status->isOpen()) {
                $this->alerts->resolve(self::escalationAlertKey($request), "Request {$status->getLabel()}");
            }

            $this->audit->log('client_request.status_changed', "Request {$request->reference()} is now {$status->getLabel()}", $request, ['from' => $from->value, 'to' => $status->value], $actor);

            if (in_array($status, [RequestStatus::WaitingOnClient, RequestStatus::Resolved, RequestStatus::Closed], true)) {
                $this->notify($this->clientRecipients($request), $request, 'Request '.mb_strtolower($status->getLabel()), $note, $actor);
            }
        });
    }

    /**
     * Raise an open request's urgency: the client or the agency gives a
     * reason, the agency is alerted and the request becomes urgent.
     */
    public function escalate(ClientRequest $request, User $user, string $reason): void
    {
        if (! $request->status->isOpen()) {
            throw ValidationException::withMessages(['reason' => 'Only an open request can be escalated.']);
        }

        DB::transaction(function () use ($request, $user, $reason): void {
            $urgentDue = now()->addHours(RequestPriority::Urgent->targetHours());

            $request->forceFill([
                'escalated_at' => now(),
                'escalation_reason' => mb_substr($reason, 0, 500),
                'priority' => RequestPriority::Urgent,
                'due_at' => $request->due_at !== null && $request->due_at->lt($urgentDue) ? $request->due_at : $urgentDue,
            ])->save();

            $workspaceName = $request->workspace?->name ?? 'a client';

            $this->alerts->raise(
                self::escalationAlertKey($request),
                AlertSeverity::Warning,
                "Request {$request->reference()} from {$workspaceName} escalated",
                'Escalated by '.$user->name.'. Open the request in Clients → Requests.',
                context: ['client_request_id' => $request->getKey(), 'workspace_id' => $request->workspace_id],
            );

            $this->audit->log('client_request.escalated', "Request {$request->reference()} escalated", $request, ['reason' => $reason], $user);
            $this->notify($this->agencyRecipients($request), $request, 'Request escalated', $reason, $user);
        });
    }

    /**
     * A client accepts the agency's resolution and closes the request.
     */
    public function acceptResolution(ClientRequest $request, User $user): void
    {
        if ($request->status !== RequestStatus::Resolved) {
            throw ValidationException::withMessages(['status' => 'Only a resolved request can be closed.']);
        }

        $request->forceFill(['status' => RequestStatus::Closed, 'closed_at' => now()])->save();
        $this->audit->log('client_request.closed', "Request {$request->reference()} closed by the client", $request, user: $user);
    }

    public static function escalationAlertKey(ClientRequest $request): string
    {
        return 'client_request.escalated.'.$request->getKey();
    }

    public function isClient(User $user): bool
    {
        return $user->hasPermission(Permission::UseClientPortal);
    }

    public function isAgency(User $user): bool
    {
        return $user->hasPermission(Permission::ManageRequests);
    }

    private function reopenAfterClientReply(ClientRequest $request): void
    {
        $request->forceFill(['status' => RequestStatus::Open, 'resolved_at' => null])->save();
    }

    /**
     * Who on the agency side hears about a request: its assignee, else the
     * client's account manager, else the organization's owners and admins.
     *
     * @return Collection<int, User>
     */
    private function agencyRecipients(ClientRequest $request): Collection
    {
        $direct = collect([$request->assignee, $request->workspace?->accountManager])
            ->map(fn (?User $user): ?User => $this->activeMember($user))
            ->filter()
            ->unique('id');

        if ($direct->isNotEmpty()) {
            return $direct->values();
        }

        return Membership::query()
            ->where('organization_id', $request->organization_id)
            ->where('is_active', true)
            ->whereIn('role', [UserRole::Owner, UserRole::Admin])
            ->with('user')
            ->get()
            ->map(fn (Membership $membership): ?User => $membership->user)
            ->filter(fn (?User $user): bool => $user !== null && $user->is_active !== false)
            ->values();
    }

    /**
     * The client user who raised the request, while still an active member.
     *
     * @return Collection<int, User>
     */
    private function clientRecipients(ClientRequest $request): Collection
    {
        $raiser = $this->activeMember($request->raisedBy);

        return $raiser !== null && $raiser->currentRole() === UserRole::Client
            ? collect([$raiser])
            : collect();
    }

    /**
     * The user, if they are an active member of the current organization.
     */
    private function activeMember(?User $user): ?User
    {
        if ($user === null || $user->is_active === false) {
            return null;
        }

        return $user->currentMembership() !== null ? $user : null;
    }

    /**
     * @param  Collection<int, User>  $recipients
     */
    private function notify(Collection $recipients, ClientRequest $request, string $headline, ?string $detail, User $actor): void
    {
        $recipients = $recipients->reject(fn (User $user): bool => $user->is($actor));

        if ($recipients->isEmpty()) {
            return;
        }

        $url = route('filament.admin.resources.client-requests.view', [
            'tenant' => $request->organization?->slug,
            'record' => $request->getKey(),
        ]);

        Notification::send($recipients, new ClientRequestNotification($request, $headline, $detail === null ? null : mb_substr($detail, 0, 1000), $url));
    }

    /**
     * @template TEnum of \BackedEnum
     *
     * @param  class-string<TEnum>  $enum
     * @return TEnum|null
     */
    private function enum(string $enum, mixed $value): mixed
    {
        if ($value === null || $value === '' || $value instanceof $enum) {
            return $value === '' ? null : $value;
        }

        return $enum::from($value);
    }

    /**
     * When the first answer is due: the shortest response time among the
     * client's service agreements in force today. Null when none sets one.
     */
    private function responseDeadline(Workspace $workspace): ?CarbonImmutable
    {
        $hours = $this->agreementsInForce($workspace)->whereNotNull('response_hours')->min('response_hours');

        return $hours === null ? null : CarbonImmutable::now()->addHours((int) $hours);
    }

    /**
     * When the request is due: the priority's resolution target, brought
     * forward for a change or new work to the shortest turnaround among the
     * client's service agreements in force, counted in working days.
     */
    private function resolutionDeadline(Workspace $workspace, ?RequestCategory $category, RequestPriority $priority): CarbonImmutable
    {
        $byPriority = CarbonImmutable::now()->addHours($priority->targetHours());

        if (! in_array($category, [RequestCategory::ChangeRequest, RequestCategory::NewRequirement], true)) {
            return $byPriority;
        }

        $days = $this->agreementsInForce($workspace)->whereNotNull('turnaround_days')->min('turnaround_days');

        if ($days === null) {
            return $byPriority;
        }

        $byTurnaround = WorkingDays::add(CarbonImmutable::now(TenantContext::timezone()), (int) $days, TenantContext::organization())->setTimezone((string) config('app.timezone'));

        return $byTurnaround->lt($byPriority) ? $byTurnaround : $byPriority;
    }

    /**
     * @return Builder<ServiceAgreement>
     */
    private function agreementsInForce(Workspace $workspace): Builder
    {
        return ServiceAgreement::query()
            ->where('workspace_id', $workspace->getKey())
            ->where('status', AgreementStatus::Active)
            ->whereDate('starts_on', '<=', today())
            ->where(fn (Builder $query) => $query->whereNull('ends_on')->orWhereDate('ends_on', '>=', today()));
    }
}

<?php

namespace App\Services\Lms;

use App\Enums\AlertSeverity;
use App\Enums\DistributionStatus;
use App\Enums\InboundChannel;
use App\Enums\InboundStatus;
use App\Enums\Integration;
use App\Enums\LmsMilestone;
use App\Enums\LmsOutcome;
use App\Enums\StatusHistoryKind;
use App\Models\InboundMessage;
use App\Models\Lead;
use App\Models\LeadLmsState;
use App\Models\LmsEmployee;
use App\Models\LmsStatusMapping;
use App\Services\Distribution\DistributionEngine;
use App\Services\Leads\LeadTimeline;
use App\Services\Monitoring\AlertManager;
use App\Support\Tenancy\TenantContext;
use App\Support\Timestamp;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Applies LMS lifecycle events (contract v1) to FynnHub's mirror of the
 * lead's LMS state.
 *
 * Ordering: each lead's events carry a sequence. An old or repeated
 * sequence is ignored; a sequence that skips ahead is held until the
 * missing one arrives or the gap wait expires (then it is applied anyway,
 * after an LMS state pull when possible).
 *
 * Milestones only move forward. The outcome is derived from the current LMS
 * status fields each time, so a lead the LMS revives loses its old outcome.
 */
class LmsEventProcessor
{
    /**
     * Status fields from the most advanced stage to the earliest.
     *
     * @var list<string>
     */
    private const array StatusFields = ['disbursal_status', 'underwriting_status', 'journey_status', 'eligibility_status', 'follow_up_status', 'record_status'];

    /**
     * @var array<string, ?LmsStatusMapping>
     */
    private array $mappings = [];

    public function __construct(
        private LeadTimeline $timeline,
        private LmsStateUpdater $updater,
        private AlertManager $alerts,
        private DistributionEngine $distribution,
    ) {}

    public function process(InboundMessage $message, bool $acceptGap = false): void
    {
        $event = $message->decodedBody() ?? [];
        $lead = Lead::query()->where('central_lead_id', (string) ($event['central_lead_id'] ?? ''))->first();

        if ($lead === null) {
            $this->finish($message, InboundStatus::Rejected, 'Unknown central_lead_id.');
            $this->alerts->raise('lms.unknown_lead', AlertSeverity::Warning, 'LMS sent events for leads FynnHub does not know', 'Event '.($event['event_id'] ?? '?').' names an unknown central_lead_id.', Integration::Lms);

            return;
        }

        if (! $this->mayReportOn($message, $lead)) {
            $this->finish($message, InboundStatus::Rejected, 'The lead belongs with another LMS than the one that sent the event.');
            $this->alerts->raise('lms.foreign_lead', AlertSeverity::Warning, 'An LMS sent events for leads that belong with another LMS', 'Event '.($event['event_id'] ?? '?').' is about lead '.$lead->reference.'. Check which client the LMS\'s API client is limited to (Integrations).', Integration::Lms);

            return;
        }

        $message->forceFill(['lead_id' => $lead->getKey()])->save();

        $applied = DB::transaction(function () use ($message, $lead, $event, $acceptGap): bool {
            $stateId = LeadLmsState::query()->firstOrCreate(['lead_id' => $lead->getKey()])->getKey();
            $state = LeadLmsState::query()->whereKey($stateId)->lockForUpdate()->firstOrFail();
            $sequence = (int) ($event['sequence'] ?? 0);

            if ($sequence <= $state->last_sequence) {
                $this->finish($message, InboundStatus::Processed, 'Ignored: sequence '.$sequence.' is not newer than '.$state->last_sequence.'.');

                return false;
            }

            if ($sequence > $state->last_sequence + 1 && ! $acceptGap) {
                $message->forceFill([
                    'status' => InboundStatus::Held,
                    'status_reason' => 'Waiting for sequence '.($state->last_sequence + 1).'.',
                    'available_at' => $message->available_at ?? now()->addMinutes((int) config('fynnhub.lms.event_gap_wait_minutes')),
                ])->save();

                return false;
            }

            $skippedSequences = $sequence > $state->last_sequence + 1;

            $this->apply($lead, $state, $event);

            $state->forceFill(['last_sequence' => $sequence])->save();

            $this->finish($message, InboundStatus::Processed, $skippedSequences ? 'Applied after a sequence gap.' : null);

            return true;
        });

        if ($applied) {
            $this->releaseNext($lead);
        }
    }

    /**
     * The inbox's id for an event: each LMS numbers its own events, so a
     * client's own LMS has its ids apart from the organization's.
     */
    public static function externalId(int $lmsScope, string $eventId): string
    {
        return $lmsScope === 0 ? $eventId : 'client-'.$lmsScope.':'.$eventId;
    }

    /**
     * Whether the message's sender is the LMS the lead belongs with: an API
     * client limited to a client that has an LMS of its own is that LMS,
     * any other is the organization's, and one limited to a client may
     * report on that client's leads only. Events FLI fetched itself have no
     * sender.
     */
    private function mayReportOn(InboundMessage $message, Lead $lead): bool
    {
        $sender = $message->apiClient;

        if ($sender === null) {
            return true;
        }

        return $lead->currentLmsScope() === $sender->lmsScope()
            && ($sender->workspace_id === null || (int) $sender->workspace_id === (int) $lead->workspace_id);
    }

    /**
     * Apply a full state snapshot (from an event's `state` or an LMS pull).
     *
     * @param  array<string, mixed>  $snapshot
     */
    public function applySnapshot(Lead $lead, array $snapshot, ?int $sequence = null): void
    {
        DB::transaction(function () use ($lead, $snapshot, $sequence): void {
            $stateId = LeadLmsState::query()->firstOrCreate(['lead_id' => $lead->getKey()])->getKey();
            $state = LeadLmsState::query()->whereKey($stateId)->lockForUpdate()->firstOrFail();

            $this->apply($lead, $state, [
                'event_id' => null,
                'event_type' => 'state.synced',
                'occurred_at' => now()->toIso8601String(),
                'lms_record_type' => $snapshot['lms_record_type'] ?? null,
                'lms_record_id' => $snapshot['lms_record_id'] ?? null,
                'data' => [],
                'state' => $snapshot,
            ]);

            if ($sequence !== null && $sequence > $state->last_sequence) {
                $state->forceFill(['last_sequence' => $sequence])->save();
            }
        });
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function apply(Lead $lead, LeadLmsState $state, array $event): void
    {
        $type = (string) ($event['event_type'] ?? '');
        $data = (array) ($event['data'] ?? []);
        $eventId = isset($event['event_id']) ? (string) $event['event_id'] : null;
        $occurredAt = Timestamp::parse($event['occurred_at'] ?? null) ?? now()->toImmutable();

        $state->fill(array_filter([
            'lms_record_type' => $event['lms_record_type'] ?? null,
            'lms_record_id' => isset($event['lms_record_id']) ? (string) $event['lms_record_id'] : null,
            'lms_lead_id' => $this->scalar($data['lms_lead_id'] ?? null),
            'lms_application_id' => $this->scalar($data['application_id'] ?? null),
        ], fn (mixed $value): bool => $value !== null));

        $this->acceptIfNeeded($lead, $state);

        $label = $this->applyEventData($lead, $state, $type, $data, $eventId, $occurredAt);

        if (isset($event['state']) && is_array($event['state'])) {
            $this->overlaySnapshot($state, $event['state']);
        }

        $state->fill([
            'last_event_type' => $type,
            'last_event_at' => $occurredAt,
            'synced_at' => now(),
        ])->save();

        $moved = $this->advanceMilestone($lead, $state, $eventId, $occurredAt);
        $changed = $type === 'lead.deleted'
            ? $this->updater->setOutcome($lead, LmsOutcome::DeletedInLms, 'Deleted in LMS', $eventId, $occurredAt)
            : $this->deriveOutcome($lead, $state, $eventId, $occurredAt);

        if (! $moved && ! $changed && $label !== null) {
            $this->timeline->record($lead, StatusHistoryKind::Lms, $label, null, null, null, $eventId, $occurredAt);
        }

        $lead->forceFill(['lms_status_label' => $label ?? $lead->lms_status_label, 'lms_synced_at' => now()])->save();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function applyEventData(Lead $lead, LeadLmsState $state, string $type, array $data, ?string $eventId, CarbonImmutable $occurredAt): ?string
    {
        switch ($type) {
            case 'lead.assigned':
            case 'lead.reassigned':
            case 'application.owner_changed':
                $name = $this->applyAssignment($lead, $state, $data);
                $assigneeId = $this->scalar(Arr::get($data, 'assignee.lms_employee_id'));

                if ($assigneeId !== null && $type !== 'application.owner_changed') {
                    $state->save();
                    $this->distribution->assignmentReported($lead, $assigneeId, $name);
                }

                return match ($type) {
                    'lead.assigned' => 'Assigned to '.($name ?? 'an LMS user'),
                    'lead.reassigned' => 'Reassigned to '.($name ?? 'another LMS user'),
                    default => 'Application owner changed to '.($name ?? 'another LMS user'),
                };

            case 'lead.follow_up_recorded':
                $status = $this->scalar($data['follow_up_status'] ?? null);
                $state->fill(['follow_up_status' => $status, 'last_follow_up_at' => $occurredAt]);

                return $this->label('follow_up_status', $status, 'Follow-up recorded');

            case 'lead.converted':
                return 'Converted to an LMS lead';

            case 'application.stage_changed':
            case 'application.outcome_changed':
                $field = (string) ($data['field'] ?? '');
                $value = $this->scalar($data['value'] ?? null);

                if (! in_array($field, self::StatusFields, true)) {
                    return 'Application updated';
                }

                $state->setAttribute($field, $value);

                if (in_array($value, ['approved', 'sanctioned'], true)) {
                    $state->fill([
                        'approved_amount' => is_numeric($data['amount'] ?? null) ? $data['amount'] : $state->approved_amount,
                        'approved_at' => $state->approved_at ?? $occurredAt,
                        'lender' => $this->scalar($data['lender'] ?? null) ?? $state->lender,
                    ]);
                }

                return $this->label($field, $value, Str::headline($field).': '.$value);

            case 'application.disbursed':
                $state->fill([
                    'disbursal_status' => 'disbursed',
                    'disbursed_amount' => is_numeric($data['amount'] ?? null) ? $data['amount'] : $state->disbursed_amount,
                    'disbursed_at' => Timestamp::parse($data['disbursed_at'] ?? null) ?? $occurredAt,
                    'lender' => $this->scalar($data['lender'] ?? null) ?? $state->lender,
                ]);

                return 'Disbursed';

            case 'lead.status_changed':
                $status = $this->scalar($data['status'] ?? null);
                $state->fill(['record_status' => $status]);

                return $this->label('record_status', $status, 'LMS status changed');

            case 'lead.deleted':
                return 'Deleted in LMS';

            case 'application.documents_completed':
                return 'Documents completed';

            case 'state.synced':
                return null;

            default:
                return 'LMS event: '.Str::limit($type, 60);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function applyAssignment(Lead $lead, LeadLmsState $state, array $data): ?string
    {
        $assignee = (array) ($data['assignee'] ?? []);

        foreach (['assignee' => $assignee, 'manager' => (array) ($data['manager'] ?? []), 'team_leader' => (array) ($data['team_leader'] ?? []), 'caller' => (array) ($data['caller'] ?? [])] as $person) {
            $id = $this->scalar($person['lms_employee_id'] ?? null);

            if ($id !== null && filled($person['name'] ?? null)) {
                LmsEmployee::query()->updateOrCreate(['lms_scope' => $lead->currentLmsScope(), 'lms_employee_id' => $id], [
                    'name' => Str::limit((string) $person['name'], 250, ''),
                    'designation' => $this->scalar($person['designation'] ?? null),
                    'last_seen_at' => now(),
                ]);
            }
        }

        $state->fill([
            'assignee_lms_id' => $this->scalar($assignee['lms_employee_id'] ?? null) ?? $state->assignee_lms_id,
            'assignee_name' => $this->scalar($assignee['name'] ?? null) ?? $state->assignee_name,
            'manager_name' => $this->scalar(Arr::get($data, 'manager.name')) ?? $state->manager_name,
            'team_leader_name' => $this->scalar(Arr::get($data, 'team_leader.name')) ?? $state->team_leader_name,
            'caller_name' => $this->scalar(Arr::get($data, 'caller.name')) ?? $state->caller_name,
        ]);

        return $this->scalar($assignee['name'] ?? null);
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    private function overlaySnapshot(LeadLmsState $state, array $snapshot): void
    {
        $state->fill(array_filter([
            ...Arr::only($snapshot, [...self::StatusFields, 'lms_lead_id', 'lms_application_id', 'lender']),
            'assignee_lms_id' => Arr::get($snapshot, 'assignee.lms_employee_id'),
            'assignee_name' => Arr::get($snapshot, 'assignee.name'),
            'manager_name' => Arr::get($snapshot, 'manager.name'),
            'team_leader_name' => Arr::get($snapshot, 'team_leader.name'),
            'caller_name' => Arr::get($snapshot, 'caller.name'),
            'approved_amount' => is_numeric($snapshot['approved_amount'] ?? null) ? $snapshot['approved_amount'] : null,
            'disbursed_amount' => is_numeric($snapshot['disbursed_amount'] ?? null) ? $snapshot['disbursed_amount'] : null,
            'disbursed_at' => Timestamp::parse($snapshot['disbursed_at'] ?? null),
        ], fn (mixed $value): bool => $value !== null && $value !== ''));
    }

    /**
     * Advance to the furthest milestone the current state shows.
     */
    private function advanceMilestone(Lead $lead, LeadLmsState $state, ?string $eventId, CarbonImmutable $occurredAt): bool
    {
        /** @var Collection<int, array{0: LmsMilestone, 1: string}> $candidates */
        $candidates = collect();

        if ($state->assignee_name !== null || $state->assignee_lms_id !== null) {
            $candidates->push([LmsMilestone::Assigned, 'Assigned to '.($state->assignee_name ?? 'an LMS user')]);
        }

        if ($state->lms_application_id !== null) {
            $candidates->push([LmsMilestone::Application, 'Application created']);
        }

        foreach (self::StatusFields as $field) {
            $mapping = $this->mapping($field, $state->getAttribute($field));

            if ($mapping?->milestone !== null) {
                $candidates->push([$mapping->milestone, $mapping->label]);
            }
        }

        $furthest = $candidates->sortByDesc(fn (array $candidate): int => $candidate[0]->rank())->first();

        return $furthest !== null && $this->updater->advance($lead, $furthest[0], $furthest[1], $eventId, $occurredAt);
    }

    private function deriveOutcome(Lead $lead, LeadLmsState $state, ?string $eventId, CarbonImmutable $occurredAt): bool
    {
        foreach (self::StatusFields as $field) {
            $value = $state->getAttribute($field);

            if ($value === null) {
                continue;
            }

            $mapping = $this->mapping($field, $value);

            if ($mapping === null) {
                $this->alerts->raise("lms.unmapped_status.{$field}", AlertSeverity::Info, 'An LMS status has no FynnHub mapping', "{$field} = {$value}. Add it under Configuration > LMS status mappings.", Integration::Lms);

                continue;
            }

            if ($mapping->outcome !== null) {
                return $this->updater->setOutcome($lead, $mapping->outcome, $mapping->label, $eventId, $occurredAt);
            }

            if ($mapping->milestone !== null) {
                break;
            }
        }

        return $lead->lms_outcome !== null && $lead->lms_outcome !== LmsOutcome::DeletedInLms
            && $this->updater->setOutcome($lead, null, 'Active again in LMS', $eventId, $occurredAt);
    }

    private function acceptIfNeeded(Lead $lead, LeadLmsState $state): void
    {
        $waiting = in_array($lead->distribution_status, [DistributionStatus::Pending, DistributionStatus::Failed], true);

        if ($waiting && $state->lms_record_id !== null) {
            $this->updater->markAccepted($lead, $state->lms_record_type, $state->lms_record_id);
        }
    }

    private function mapping(string $field, mixed $value): ?LmsStatusMapping
    {
        if ($value === null || $value === '') {
            return null;
        }

        $key = TenantContext::id().'|'.$field.'|'.$value;

        if (! array_key_exists($key, $this->mappings)) {
            $this->mappings[$key] = LmsStatusMapping::query()
                ->where('field', $field)
                ->where('lms_value', (string) $value)
                ->where('is_active', true)
                ->first();
        }

        return $this->mappings[$key];
    }

    private function label(string $field, ?string $value, string $fallback): string
    {
        return $this->mapping($field, $value)?->label ?? ($value === null ? $fallback : $fallback.': '.$value);
    }

    /**
     * Process the lead's held event that is now next in sequence, if any.
     */
    private function releaseNext(Lead $lead): void
    {
        $next = (int) LeadLmsState::query()->where('lead_id', $lead->getKey())->value('last_sequence') + 1;

        $held = InboundMessage::query()
            ->where('channel', InboundChannel::LmsEvent)
            ->where('lead_id', $lead->getKey())
            ->where('status', InboundStatus::Held)
            ->get()
            ->first(fn (InboundMessage $message): bool => (int) ($message->decodedBody()['sequence'] ?? 0) === $next);

        if ($held !== null) {
            $this->process($held);
        }
    }

    private function finish(InboundMessage $message, InboundStatus $status, ?string $reason): void
    {
        $message->forceFill(['status' => $status, 'status_reason' => $reason, 'processed_at' => now(), 'available_at' => null])->save();
    }

    private function scalar(mixed $value): ?string
    {
        return is_scalar($value) && (string) $value !== '' ? Str::limit((string) $value, 250, '') : null;
    }
}

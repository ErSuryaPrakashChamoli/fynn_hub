<?php

namespace App\Services\Leads;

use App\Enums\DistributionStatus;
use App\Enums\IntegrationType;
use App\Enums\LmsMilestone;
use App\Enums\LmsOutcome;
use App\Enums\StatusHistoryKind;
use App\Models\IntegrationConnection;
use App\Models\Lead;
use App\Models\LeadLmsState;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Support\Timestamp;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Sales progress recorded by the team for a lead no LMS holds: an
 * organization without an LMS connection, or a lead that will not be sent
 * to one. It fills the same milestone, outcome and amounts LMS events
 * would, so qualified-lead, quality, attribution and cost-per-lead reports
 * work without an LMS. For a lead in the LMS, the LMS stays the authority.
 */
class SalesOutcomeRecorder
{
    /**
     * Milestones a team member can record; acceptance and assignment are
     * LMS events.
     *
     * @var list<LmsMilestone>
     */
    public const array Milestones = [
        LmsMilestone::Contacted, LmsMilestone::Qualified, LmsMilestone::Application,
        LmsMilestone::InProcess, LmsMilestone::Approved, LmsMilestone::Disbursed,
    ];

    /**
     * Outcomes a team member can record; the others come only from an LMS.
     *
     * @var list<LmsOutcome>
     */
    public const array Outcomes = [
        LmsOutcome::NotInterested, LmsOutcome::NotEligible, LmsOutcome::NotApproved,
        LmsOutcome::Dropped, LmsOutcome::CarryForward, LmsOutcome::OnHold,
    ];

    /**
     * The "outcome" that clears the current one: the lead is open again.
     */
    public const string Reopen = 'reopen';

    public function __construct(
        private LeadTimeline $timeline,
        private AuditLogger $audit,
    ) {}

    /**
     * Whether the team, not an LMS, holds this lead's sales progress.
     */
    public function canRecord(Lead $lead): bool
    {
        if ($lead->lms_record_id !== null || in_array($lead->distribution_status, [DistributionStatus::Delivered, DistributionStatus::DuplicateInLms], true)) {
            return false;
        }

        // Not distributable or refused by the LMS: it will not reach one.
        if (! in_array($lead->distribution_status, [DistributionStatus::Pending, DistributionStatus::HeldForReview, DistributionStatus::Failed], true)) {
            return true;
        }

        $connection = IntegrationConnection::forCurrentTenant(IntegrationType::Lms);

        return $connection === null || ! $connection->is_enabled || ! $connection->isUsable();
    }

    /**
     * Milestones still ahead of the lead (milestones only move forward).
     *
     * @return list<LmsMilestone>
     */
    public function nextMilestones(Lead $lead): array
    {
        return array_values(array_filter(self::Milestones, fn (LmsMilestone $milestone): bool => $milestone->isAfter($lead->lms_milestone)));
    }

    /**
     * @param  array{milestone?: string|null, outcome?: string|null, amount?: mixed, occurred_at?: mixed, note?: string|null}  $data
     *
     * @throws ValidationException
     */
    public function record(Lead $lead, array $data, User $user): void
    {
        if (! $this->canRecord($lead)) {
            throw ValidationException::withMessages(['milestone' => 'This lead is with the LMS, so its progress comes from there.']);
        }

        $valid = $this->validate($lead, $data);
        $milestone = filled($valid['milestone'] ?? null) ? LmsMilestone::from($valid['milestone']) : null;
        $outcome = $valid['outcome'] ?? null;
        $occurredAt = Timestamp::parse(filled($valid['occurred_at'] ?? null) ? (string) $valid['occurred_at'] : null) ?? CarbonImmutable::now();
        $note = filled($valid['note'] ?? null) ? Str::limit(trim((string) $valid['note']), 1000, '') : null;
        $description = 'Recorded by '.$user->name.($note === null ? '' : ': '.$note);

        DB::transaction(function () use ($lead, $milestone, $outcome, $occurredAt, $description, $valid, $user): void {
            if ($milestone !== null) {
                $previous = $lead->lms_milestone?->value;
                $lead->forceFill(['lms_milestone' => $milestone, 'lms_status_label' => $milestone->getLabel()])->save();
                $this->timeline->record($lead, StatusHistoryKind::Lms, $milestone->getLabel(), $previous, $milestone->value, $description, occurredAt: $occurredAt, user: $user);
                $this->recordAmount($lead, $milestone, $valid['amount'] ?? null, $occurredAt);
            }

            if (filled($outcome)) {
                $newOutcome = $outcome === self::Reopen ? null : LmsOutcome::from($outcome);
                $label = $newOutcome?->getLabel() ?? 'Reopened';
                $previous = $lead->lms_outcome?->value;
                $lead->forceFill(['lms_outcome' => $newOutcome, 'lms_status_label' => $label])->save();
                $this->timeline->record($lead, StatusHistoryKind::Lms, $label, $previous, $newOutcome?->value ?? 'reopened', $description, occurredAt: $occurredAt, user: $user);
            }
        });

        $this->audit->log(
            'lead.outcome_recorded',
            'Recorded sales progress on lead '.$lead->reference.': '.implode(', ', array_filter([$milestone?->getLabel(), filled($outcome) ? ($outcome === self::Reopen ? 'reopened' : LmsOutcome::from($outcome)->getLabel()) : null])),
            $lead,
            array_filter(['milestone' => $milestone?->value, 'outcome' => $outcome, 'amount' => $valid['amount'] ?? null], fn (mixed $value): bool => $value !== null && $value !== ''),
            $user,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function validate(Lead $lead, array $data): array
    {
        $validator = Validator::make($data, [
            'milestone' => ['nullable', Rule::in(array_map(fn (LmsMilestone $milestone): string => $milestone->value, $this->nextMilestones($lead)))],
            'outcome' => ['nullable', Rule::in([...array_map(fn (LmsOutcome $outcome): string => $outcome->value, self::Outcomes), self::Reopen])],
            'amount' => ['nullable', 'numeric', 'min:0', 'max:99999999999'],
            'occurred_at' => ['nullable', 'date'],
            'note' => ['nullable', 'string', 'max:1000'],
        ], [
            'milestone.in' => 'Choose a step after the lead\'s current one.',
        ]);

        $validator->after(function ($validator) use ($lead, $data): void {
            $milestone = $data['milestone'] ?? null;
            $outcome = $data['outcome'] ?? null;

            if (blank($milestone) && blank($outcome)) {
                $validator->errors()->add('milestone', 'Choose a step reached or an outcome.');
            }

            if ($outcome === self::Reopen && $lead->lms_outcome === null) {
                $validator->errors()->add('outcome', 'The lead has no outcome to reopen.');
            } elseif (filled($outcome) && $outcome === $lead->lms_outcome?->value) {
                $validator->errors()->add('outcome', 'The lead already has this outcome.');
            }

            if (filled($data['amount'] ?? null) && ! in_array($milestone, [LmsMilestone::Approved->value, LmsMilestone::Disbursed->value], true)) {
                $validator->errors()->add('amount', 'An amount goes with an approval or a disbursement.');
            }

            $occurredAt = Timestamp::parse(filled($data['occurred_at'] ?? null) ? (string) $data['occurred_at'] : null);

            if ($occurredAt !== null && $occurredAt->isAfter(now()->addMinutes(5))) {
                $validator->errors()->add('occurred_at', 'The time cannot be in the future.');
            } elseif ($occurredAt !== null && $lead->received_at !== null && $occurredAt->lt($lead->received_at->copy()->subMinutes(5))) {
                $validator->errors()->add('occurred_at', 'The time cannot be before the lead arrived.');
            }
        });

        return $validator->validate();
    }

    private function recordAmount(Lead $lead, LmsMilestone $milestone, mixed $amount, CarbonImmutable $occurredAt): void
    {
        if (! in_array($milestone, [LmsMilestone::Approved, LmsMilestone::Disbursed], true)) {
            return;
        }

        $state = LeadLmsState::query()->firstOrCreate(['lead_id' => $lead->getKey()]);
        $isApproval = $milestone === LmsMilestone::Approved;

        $state->fill([
            $isApproval ? 'approved_amount' : 'disbursed_amount' => is_numeric($amount) ? $amount : $state->{$isApproval ? 'approved_amount' : 'disbursed_amount'},
            $isApproval ? 'approved_at' : 'disbursed_at' => $occurredAt,
        ])->save();
    }
}

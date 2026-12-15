<?php

use App\Enums\DistributionStatus;
use App\Enums\IntegrationProvider;
use App\Enums\LmsMilestone;
use App\Enums\LmsOutcome;
use App\Enums\StatusHistoryKind;
use App\Models\AuditLog;
use App\Models\Lead;
use App\Models\LeadLmsState;
use App\Models\User;
use App\Services\Leads\SalesOutcomeRecorder;
use App\Services\Reports\LeadQualityReport;
use App\Services\Reports\ReportFilters;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->recorder = app(SalesOutcomeRecorder::class);
    $this->member = User::factory()->create(['name' => 'Priya Nair']);
});

/**
 * Expect recording to be refused with an error on the given field.
 *
 * @param  array<string, mixed>  $data
 */
function expectProgressRefused(Lead $lead, array $data, string $field): void
{
    expect(fn () => app(SalesOutcomeRecorder::class)->record($lead, $data, User::factory()->create()))
        ->toThrow(fn (ValidationException $exception) => expect($exception->errors())->toHaveKey($field));
}

it('records the step reached and an outcome, with who recorded them, for an organization without an LMS', function () {
    $lead = Lead::factory()->create(['received_at' => now()->subDays(3)]);

    $this->recorder->record($lead, ['milestone' => LmsMilestone::Qualified->value, 'occurred_at' => now()->subDay()->toDateTimeString(), 'note' => 'Salary slips received'], $this->member);
    $this->recorder->record($lead, ['outcome' => LmsOutcome::OnHold->value], $this->member);

    expect($lead->refresh())
        ->lms_milestone->toBe(LmsMilestone::Qualified)
        ->lms_outcome->toBe(LmsOutcome::OnHold)
        ->lms_status_label->toBe('On Hold')
        ->lms_synced_at->toBeNull();

    $changes = $lead->statusChanges()->where('kind', StatusHistoryKind::Lms)->orderBy('id')->get();

    expect($changes)->toHaveCount(2)
        ->and($changes[0])
        ->to_value->toBe('qualified')
        ->description->toBe('Recorded by Priya Nair: Salary slips received')
        ->user_id->toBe($this->member->id)
        ->occurred_at->toDateString()->toBe(now()->subDay()->toDateString())
        ->and(AuditLog::query()->where('action', 'lead.outcome_recorded')->count())->toBe(2);
});

it('counts recorded progress in the lead quality report', function () {
    $lead = Lead::factory()->create();

    $this->recorder->record($lead, ['milestone' => LmsMilestone::Approved->value], $this->member);

    expect(app(LeadQualityReport::class)->bySource(ReportFilters::fromArray([]))->sole())
        ->qualified->toBe(1)
        ->approved->toBe(1);
});

it('keeps the approved and disbursed amounts with their dates', function () {
    $lead = Lead::factory()->create(['received_at' => now()->subDays(10)]);

    $this->recorder->record($lead, ['milestone' => LmsMilestone::Approved->value, 'amount' => '2500000', 'occurred_at' => now()->subDays(2)->toDateTimeString()], $this->member);
    $this->recorder->record($lead, ['milestone' => LmsMilestone::Disbursed->value, 'amount' => '2400000'], $this->member);

    expect(LeadLmsState::query()->sole())
        ->approved_amount->toEqual(2_500_000)
        ->approved_at->toDateString()->toBe(now()->subDays(2)->toDateString())
        ->disbursed_amount->toEqual(2_400_000)
        ->disbursed_at->not->toBeNull();
});

it('reopens a lead by clearing its outcome', function () {
    $lead = Lead::factory()->create(['lms_outcome' => LmsOutcome::Dropped]);

    $this->recorder->record($lead, ['outcome' => SalesOutcomeRecorder::Reopen], $this->member);

    expect($lead->refresh()->lms_outcome)->toBeNull()
        ->and($lead->statusChanges()->sole()->to_value)->toBe('reopened');
});

it('refuses what does not make sense', function (array $attributes, array $data, string $field) {
    $lead = Lead::factory()->create(['received_at' => now()->subDay(), ...$attributes]);

    expectProgressRefused($lead, $data, $field);

    expect($lead->refresh()->statusChanges()->count())->toBe(0);
})->with([
    'nothing chosen' => [[], [], 'milestone'],
    'a step already passed' => [['lms_milestone' => LmsMilestone::Application], ['milestone' => LmsMilestone::Qualified->value], 'milestone'],
    'an LMS-only step' => [[], ['milestone' => LmsMilestone::Assigned->value], 'milestone'],
    'an LMS-only outcome' => [[], ['outcome' => LmsOutcome::RejectedByLms->value], 'outcome'],
    'the same outcome again' => [['lms_outcome' => LmsOutcome::OnHold], ['outcome' => LmsOutcome::OnHold->value], 'outcome'],
    'reopening an open lead' => [[], ['outcome' => SalesOutcomeRecorder::Reopen], 'outcome'],
    'an amount without approval' => [[], ['milestone' => LmsMilestone::Qualified->value, 'amount' => '100000'], 'amount'],
    'a time in the future' => [[], ['milestone' => LmsMilestone::Contacted->value, 'occurred_at' => now()->addDay()->toDateTimeString()], 'occurred_at'],
    'a time before the lead arrived' => [[], ['milestone' => LmsMilestone::Contacted->value, 'occurred_at' => now()->subDays(5)->toDateTimeString()], 'occurred_at'],
]);

it('leaves leads the LMS holds, or will receive, to the LMS', function (Closure $lead, bool $connected, bool $recordable) {
    if ($connected) {
        connectLms(IntegrationProvider::Simulated);
    }

    expect($this->recorder->canRecord($lead()))->toBe($recordable);
})->with([
    'delivered to the LMS' => [fn () => Lead::factory()->delivered()->create(), false, false],
    'already in the LMS' => [fn () => Lead::factory()->create(['distribution_status' => DistributionStatus::DuplicateInLms]), true, false],
    'waiting for a connected LMS' => [fn () => Lead::factory()->create(), true, false],
    'held for review with a connected LMS' => [fn () => Lead::factory()->create(['distribution_status' => DistributionStatus::HeldForReview]), true, false],
    'waiting with no LMS' => [fn () => Lead::factory()->create(), false, true],
    'not distributable' => [fn () => Lead::factory()->create(['distribution_status' => DistributionStatus::NotDistributable]), true, true],
    'rejected by the LMS' => [fn () => Lead::factory()->create(['distribution_status' => DistributionStatus::RejectedByLms]), true, true],
]);

it('refuses to record progress on a lead the LMS holds', function () {
    expectProgressRefused(Lead::factory()->delivered()->create(), ['milestone' => LmsMilestone::Qualified->value], 'milestone');
});

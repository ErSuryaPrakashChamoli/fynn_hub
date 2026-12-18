<?php

use App\Enums\AlertStatus;
use App\Enums\InboundChannel;
use App\Models\Alert;
use App\Models\InboundMessage;
use App\Models\IntegrationConnection;
use App\Models\Lead;
use App\Models\LeadLmsState;
use App\Models\ReconciliationRun;
use App\Services\Lms\LmsReconciler;
use Database\Seeders\LmsStatusMappingSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(LazilyRefreshDatabase::class);

const RECONCILE_LIST_URL = 'https://lms.example.test/api/fynnhub/v1/leads*';

beforeEach(function () {
    $this->seed(LmsStatusMappingSeeder::class);
    connectLms();

    $this->lead = Lead::factory()->delivered()->create();
    LeadLmsState::query()->create(['lead_id' => $this->lead->id, 'lms_record_id' => $this->lead->lms_record_id, 'last_sequence' => 1]);
});

/**
 * One lead as the LMS lists it for reconciliation.
 *
 * @param  array<string, mixed>  $state
 * @return array<string, mixed>
 */
function listedLead(Lead $lead, int $sequence, array $state = []): array
{
    return [
        'central_lead_id' => $lead->central_lead_id,
        'lms_record_type' => 'ai_customer_record',
        'lms_record_id' => $lead->lms_record_id,
        'sequence' => $sequence,
        'state' => $state,
    ];
}

/**
 * @param  array<string, mixed>  $data
 * @return array<string, mixed>
 */
function missedEvent(Lead $lead, int $sequence, string $type, array $data = []): array
{
    return [
        'event_id' => 'evt_reconcile_'.$sequence,
        'event_type' => $type,
        'event_version' => 1,
        'occurred_at' => now()->subMinutes(10 - $sequence)->toIso8601String(),
        'central_lead_id' => $lead->central_lead_id,
        'lms_record_type' => 'ai_customer_record',
        'lms_record_id' => $lead->lms_record_id,
        'sequence' => $sequence,
        'data' => $data,
    ];
}

it('fetches the events a lead missed and applies them in order', function () {
    Http::fake([
        '*/events*' => Http::response(['data' => [
            missedEvent($this->lead, 2, 'lead.assigned', ['assignee' => ['lms_employee_id' => 'E-104', 'name' => 'Priya Sharma']]),
            missedEvent($this->lead, 3, 'application.disbursed', ['amount' => 2400000, 'lender' => 'HDFC Bank']),
        ]]),
        RECONCILE_LIST_URL => Http::response(['data' => [listedLead($this->lead, 3)], 'next_cursor' => null]),
    ]);

    $run = app(LmsReconciler::class)->run();

    expect($run->refresh())
        ->status->toBe('completed')
        ->checked->toBe(1)
        ->mismatches->toBe(1)
        ->updated->toBe(1)
        ->and($run->items()->sole())
        ->issue->toBe('behind_lms')
        ->details->toBe(['local_sequence' => 1, 'lms_sequence' => 3, 'events_recovered' => 2]);

    expect(LeadLmsState::query()->sole())
        ->last_sequence->toBe(3)
        ->assignee_name->toBe('Priya Sharma')
        ->disbursed_amount->toEqual(2_400_000)
        ->lender->toBe('HDFC Bank')
        ->and(InboundMessage::query()->where('channel', InboundChannel::LmsEvent)->count())->toBe(2);

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/events?after_sequence=1'));
});

it('applies the LMS\'s current state when the missed events cannot be fetched', function () {
    Http::fake([
        '*/events*' => Http::response(['message' => 'Unavailable'], 503),
        RECONCILE_LIST_URL => Http::response(['data' => [listedLead($this->lead, 5, [
            'assignee' => ['lms_employee_id' => 'E-200', 'name' => 'Rahul Verma'],
            'approved_amount' => 1800000,
        ])], 'next_cursor' => null]),
    ]);

    $run = app(LmsReconciler::class)->run();

    expect($run->refresh()->status)->toBe('completed')
        ->and($run->items()->sole()->details['events_recovered'])->toBe(0)
        ->and(LeadLmsState::query()->sole())
        ->last_sequence->toBe(5)
        ->assignee_name->toBe('Rahul Verma')
        ->approved_amount->toEqual(1_800_000);
});

it('leaves leads that are up to date alone and reports leads FLI does not know', function () {
    Http::fake([
        RECONCILE_LIST_URL => Http::response(['data' => [
            listedLead($this->lead, 1),
            ['central_lead_id' => 'FH-UNKNOWN-1', 'lms_record_id' => '999', 'sequence' => 4],
        ], 'next_cursor' => null]),
    ]);

    $run = app(LmsReconciler::class)->run();

    expect($run->refresh())
        ->checked->toBe(2)
        ->mismatches->toBe(1)
        ->updated->toBe(0)
        ->and($run->items()->sole())
        ->issue->toBe('unknown_in_fynnhub')
        ->details->toBe(['central_lead_id' => 'FH-UNKNOWN-1', 'lms_record_id' => '999']);

    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/events'));
});

it('follows the list page by page', function () {
    $second = Lead::factory()->delivered()->create();

    Http::fake([
        RECONCILE_LIST_URL => Http::sequence()
            ->push(['data' => [listedLead($this->lead, 1)], 'next_cursor' => 'page-2'])
            ->push(['data' => [listedLead($second, 0)], 'next_cursor' => null]),
    ]);

    $run = app(LmsReconciler::class)->run();

    expect($run->refresh()->checked)->toBe(2);

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'cursor=page-2'));
});

it('looks back a week the first time, then from an hour before the last completed run', function () {
    $this->freezeTime();
    Http::fake([RECONCILE_LIST_URL => Http::response(['data' => [], 'next_cursor' => null])]);

    app(LmsReconciler::class)->run();
    $this->travel(2)->hours();
    app(LmsReconciler::class)->run();

    $since = Http::recorded()->map(fn (array $pair): string => $pair[0]['updated_since'] ?? '')->all();

    expect($since)->toBe([
        now()->subHours(2)->subDays(7)->utc()->toIso8601ZuluString(),
        now()->subHours(3)->utc()->toIso8601ZuluString(),
    ]);
});

it('marks the run failed and raises an alert when the LMS cannot list leads, and clears it on the next success', function (Closure $answer) {
    Http::fake([RECONCILE_LIST_URL => Http::sequence()
        ->pushResponse($answer())
        ->push(['data' => [], 'next_cursor' => null]),
    ]);

    $failed = app(LmsReconciler::class)->run();

    expect($failed->refresh()->status)->toBe('failed')
        ->and(Alert::query()->where('key', 'lms.reconciliation_failed')->sole()->status)->toBe(AlertStatus::Open);

    app(LmsReconciler::class)->run();

    expect(Alert::query()->where('key', 'lms.reconciliation_failed')->sole()->status)->toBe(AlertStatus::Resolved);
})->with([
    'an error' => [fn () => Http::response(['message' => 'Down'], 500)],
    'a web page instead of the list' => [fn () => Http::response('<!doctype html><title>Sign in</title>')],
]);

it('skips the run when the organization has no LMS connection', function () {
    IntegrationConnection::query()->delete();
    Http::fake();

    expect(app(LmsReconciler::class)->run()->status)->toBe('skipped')
        ->and(ReconciliationRun::query()->sole()->error)->toContain('no enabled LMS connection');

    Http::assertNothingSent();
});

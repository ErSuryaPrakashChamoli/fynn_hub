<?php

use App\Enums\AlertStatus;
use App\Enums\ApiClientKind;
use App\Enums\DecisionOutcome;
use App\Enums\DeliveryStatus;
use App\Enums\DeliveryTarget;
use App\Enums\DistributionStatus;
use App\Enums\DistributionStrategy;
use App\Enums\InboundChannel;
use App\Enums\InboundStatus;
use App\Enums\IntegrationProvider;
use App\Enums\IntegrationType;
use App\Enums\StatusHistoryKind;
use App\Jobs\RunLmsReconciliation;
use App\Models\Alert;
use App\Models\DistributionPolicy;
use App\Models\InboundMessage;
use App\Models\IntegrationConnection;
use App\Models\Lead;
use App\Models\LmsEmployee;
use App\Models\Organization;
use App\Models\OutboundDelivery;
use App\Models\ReconciliationRun;
use App\Models\Workspace;
use App\Services\Distribution\AssignmentCandidate;
use App\Services\Distribution\CandidateDirectory;
use App\Services\Distribution\Factors\PerformanceHistory;
use App\Services\Distribution\LeadDistributor;
use App\Services\Distribution\RoutingContext;
use App\Services\Distribution\Strategies\WeightedStrategy;
use App\Services\Leads\LeadTimeline;
use App\Services\Leads\SalesOutcomeRecorder;
use App\Services\Lms\LmsReconciler;
use App\Services\Lms\LmsStateUpdater;
use App\Services\Lms\TenantLmsClient;
use App\Services\Outbound\DeliveryProcessor;
use App\Services\Outbound\OutboundDispatcher;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\LmsStatusMappingSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

uses(LazilyRefreshDatabase::class);

/**
 * An agency with its own LMS, a client with an LMS of its own (Acme) and
 * one without (Birla).
 */
beforeEach(function () {
    Http::preventStrayRequests();
    $this->seed(LmsStatusMappingSeeder::class);
    $this->acme = Workspace::factory()->create(['name' => 'Acme']);
    $this->birla = Workspace::factory()->create(['name' => 'Birla']);
    $this->agencyLms = connectLms();
    $this->acmeLms = connectLms(attributes: ['workspace_id' => $this->acme->id, 'base_url' => 'https://acme-lms.example.test', 'api_key' => 'acme-key', 'signing_secret' => 'acme-secret']);
});

/**
 * Both LMSs accept leads, answering with the same record id.
 */
function bothLmsesAccept(): void
{
    Http::fake([
        'https://lms.example.test/*' => Http::response(['accepted' => true, 'lms_record_id' => '12'], 201),
        'https://acme-lms.example.test/*' => Http::response(['accepted' => true, 'lms_record_id' => '12'], 201),
    ]);
}

function leadOf(Workspace $client, array $attributes = []): Lead
{
    return Lead::factory()->create(['workspace_id' => $client->id, ...$attributes]);
}

function deliverLead(Lead $lead): OutboundDelivery
{
    return app(DeliveryProcessor::class)->process(app(LeadDistributor::class)->queue($lead)->getKey());
}

/**
 * @return list<string> the hosts called, with the API key each was given
 */
function lmsCalls(): array
{
    return Http::recorded()->map(fn (array $pair): string => parse_url($pair[0]->url(), PHP_URL_HOST).' '.Str::after($pair[0]->header('Authorization')[0], 'Bearer '))->all();
}

/**
 * @return array<string, mixed>
 */
function assignedEvent(Lead $lead, int $sequence, string $employeeId, string $name, ?string $eventId = null): array
{
    return [
        'event_id' => $eventId ?? 'evt_'.Str::ulid(),
        'event_type' => 'lead.assigned',
        'occurred_at' => now()->toIso8601String(),
        'central_lead_id' => $lead->central_lead_id,
        'lms_record_id' => '12',
        'sequence' => $sequence,
        'data' => ['assignee' => ['lms_employee_id' => $employeeId, 'name' => $name]],
    ];
}

it('sends a client\'s leads to its own LMS and every other client\'s to the organization\'s', function () {
    bothLmsesAccept();

    deliverLead($acmeLead = leadOf($this->acme));
    deliverLead($birlaLead = leadOf($this->birla));

    expect(lmsCalls())->toBe(['acme-lms.example.test acme-key', 'lms.example.test lms-test-key'])
        ->and($acmeLead->fresh())
        ->distribution_status->toBe(DistributionStatus::Delivered)
        ->lms_scope->toBe($this->acme->id)
        ->and($birlaLead->fresh())
        ->distribution_status->toBe(DistributionStatus::Delivered)
        ->lms_scope->toBe(0);
});

it('keeps a lead with the LMS that accepted it when its client gets an LMS of its own', function () {
    Http::fake(['*' => Http::response(['accepted' => true, 'lms_record_id' => '12'], 201)]);
    deliverLead($before = leadOf($this->birla));
    connectLms(attributes: ['workspace_id' => $this->birla->id, 'base_url' => 'https://birla-lms.example.test']);
    $after = leadOf($this->birla);

    app(TenantLmsClient::class)->showLead($before->central_lead_id);
    app(TenantLmsClient::class)->showLead($after->central_lead_id);

    expect(array_slice(lmsCalls(), 1))->toBe(['lms.example.test lms-test-key', 'birla-lms.example.test lms-test-key']);
});

it('makes every call about a lead to the LMS it belongs with', function (Closure $call) {
    Http::fake(['*' => Http::response(['data' => []])]);
    $this->agencyLms->update(['settings' => ['assignment_api' => true]]);
    $this->acmeLms->update(['settings' => ['assignment_api' => true]]);
    // Also for a lead hidden from a member who may see Birla only.
    $lead = leadOf($this->acme);
    TenantContext::restrictToWorkspaces([$this->birla->id]);

    $call(app(TenantLmsClient::class), $lead->central_lead_id);

    expect(lmsCalls())->toBe(['acme-lms.example.test acme-key']);
})->with([
    'create' => [fn (TenantLmsClient $lms, string $id) => $lms->createLead(['central_lead_id' => $id], 'key-1')],
    'show' => [fn (TenantLmsClient $lms, string $id) => $lms->showLead($id)],
    'events' => [fn (TenantLmsClient $lms, string $id) => $lms->leadEvents($id)],
    'who may work it' => [fn (TenantLmsClient $lms, string $id) => $lms->assignmentCandidates($id)],
    'assignment' => [fn (TenantLmsClient $lms, string $id) => $lms->requestAssignment($id, [], 'key-1')],
]);

it('sends nothing more about a lead whose client\'s own LMS was removed', function () {
    $lead = leadOf($this->acme, ['lms_record_id' => '12', 'lms_scope' => $this->acme->id]);
    $this->acmeLms->delete();

    expect(app(TenantLmsClient::class)->forLead($lead)->isConfigured())->toBeFalse()
        ->and(app(TenantLmsClient::class)->showLead($lead->central_lead_id)->status)->toBeNull()
        ->and(app(TenantLmsClient::class)->forLead(leadOf($this->acme))->isConfigured())->toBeTrue();
});

it('leaves a lead with the LMS that answered it already holds the customer', function () {
    $lead = leadOf($this->acme);

    app(LmsStateUpdater::class)->markDuplicate($lead, 'ai_customer_record', '77');

    expect($lead->fresh()->lms_scope)->toBe($this->acme->id);
});

it('holds a client\'s leads while its own LMS is switched off, and never sends them to the organization\'s', function () {
    bothLmsesAccept();
    config(['fynnhub.retries.relay_batch_size' => 2]);
    $this->acmeLms->update(['is_enabled' => false]);
    $waiting = collect(range(1, 3))->map(fn () => app(LeadDistributor::class)->queue(leadOf($this->acme)));
    $birla = app(LeadDistributor::class)->queue(leadOf($this->birla));

    $this->artisan('fynnhub:deliveries-relay')->assertSuccessful();

    expect($birla->fresh()->status)->toBe(DeliveryStatus::Delivered)
        ->and($waiting->map(fn (OutboundDelivery $delivery): DeliveryStatus => $delivery->fresh()->status)->unique()->all())->toBe([DeliveryStatus::Pending])
        ->and(lmsCalls())->toBe(['lms.example.test lms-test-key']);

    $this->acmeLms->update(['is_enabled' => true]);
    $this->artisan('fynnhub:deliveries-relay')->assertSuccessful();

    expect(array_slice(lmsCalls(), 1))->toBe(['acme-lms.example.test acme-key', 'acme-lms.example.test acme-key']);
});

it('dispatches a lead only while the connection it goes to is on', function () {
    $dispatcher = app(OutboundDispatcher::class);
    $enabled = fn (): array => [$dispatcher->isEnabled(DeliveryTarget::Lms, leadOf($this->acme)), $dispatcher->isEnabled(DeliveryTarget::Lms, leadOf($this->birla)), $dispatcher->isEnabled(DeliveryTarget::Lms)];

    expect($enabled())->toBe([true, true, false]);

    $this->acmeLms->update(['is_enabled' => false]);
    expect($enabled())->toBe([false, true, false]);

    $this->acmeLms->update(['is_enabled' => true]);
    $this->agencyLms->update(['is_enabled' => false]);
    expect($enabled())->toBe([true, false, false]);
});

it('chooses the same connection for one lead as for many', function (IntegrationType $type) {
    // Acme has its own LMS, Birla its own website: neither counts for the other.
    connectWebsite('https://agency.example.test/status');
    connectWebsite('https://birla.example.test/status', ['workspace_id' => $this->birla->id]);
    $leads = collect([$this->acme, $this->birla])->flatMap(fn (Workspace $client): array => [
        leadOf($client),
        leadOf($client, ['lms_record_id' => '1', 'lms_scope' => 0]),
        leadOf($client, ['lms_record_id' => '2', 'lms_scope' => $this->acme->id]),
        leadOf($client, ['lms_scope' => $this->acme->id]),
    ]);

    $byConnection = IntegrationConnection::query()->where('type', $type)->get()
        ->flatMap(fn (IntegrationConnection $connection) => $connection->leads()->pluck('id')->map(fn (int $id): array => [$id, $connection->id]));
    $oneByOne = $leads->map(fn (Lead $lead): array => [$lead->id, IntegrationConnection::forLead($type, $lead)->id]);

    expect($byConnection->sortBy(0)->values()->all())->toBe($oneByOne->sortBy(0)->values()->all())
        ->and($byConnection)->toHaveCount(8)
        ->and($byConnection->pluck(1)->unique())->toHaveCount(2);
})->with([IntegrationType::Lms, IntegrationType::Website]);

it('gives a lead no connection of another organization', function () {
    $foreign = TenantContext::run(Organization::factory()->create(), fn (): Lead => Lead::factory()->create());

    $own = leadOf($this->acme);

    expect(TenantContext::run(null, fn () => IntegrationConnection::forLead(IntegrationType::Lms, $foreign)))->toBeNull()
        ->and(TenantContext::run(null, fn () => IntegrationConnection::forLead(IntegrationType::Lms, $own))->id)->toBe($this->acmeLms->id);
});

it('pushes a lead\'s status to its client\'s own website', function () {
    connectWebsite('https://agency.example.test/status');
    connectWebsite('https://acme.example.test/status', ['workspace_id' => $this->acme->id, 'api_key' => 'acme-site-key']);
    Http::fake(['*' => Http::response(['received' => true])]);

    foreach ([$this->acme, $this->birla] as $client) {
        app(LeadTimeline::class)->record(leadOf($client, ['website_lead_id' => 'site:'.$client->id]), StatusHistoryKind::Lms, 'Assigned', null, 'assigned');
    }

    expect(lmsCalls())->toBe(['acme.example.test acme-site-key', 'agency.example.test website-key'])
        ->and(OutboundDelivery::query()->where('target', DeliveryTarget::Website)->where('status', DeliveryStatus::Delivered)->count())->toBe(2);
});

it('names the client whose website refused a status in the alert', function () {
    connectWebsite('https://acme.example.test/status', ['workspace_id' => $this->acme->id]);
    Http::fake(['*' => Http::response(['message' => 'No'], 404)]);

    app(LeadTimeline::class)->record(leadOf($this->acme, ['website_lead_id' => 'site:1']), StatusHistoryKind::Lms, 'Assigned', null, 'assigned');

    expect(Alert::query()->pluck('title', 'key')->all())->toBe(['website.status_push_failed.client.'.$this->acme->id => 'Website status push failed (Acme)']);
});

it('names the client whose LMS could not take a lead in the alert', function (int $status, string $key, string $title) {
    Http::fake(['*' => Http::response(['message' => 'No'], $status)]);

    deliverLead(leadOf($this->acme));
    deliverLead(leadOf($this->birla));

    expect(Alert::query()->orderBy('id')->pluck('title', 'key')->all())->toBe([
        $key.'.client.'.$this->acme->id => $title.' (Acme)',
        $key => $title,
    ]);
})->with([
    'wrong credentials' => [401, 'lms.auth_rejected', 'The LMS rejected FynnHub\'s credentials'],
    'a lasting error' => [404, 'lms.delivery_failed', 'Leads could not be delivered to the LMS'],
]);

it('applies events only from the LMS a lead belongs with', function (string $sender, string $client, bool $isApplied) {
    $this->cipla = Workspace::factory()->create();
    $key = issueApiClient(ApiClientKind::Lms, workspace: $sender === 'agency' ? null : $this->{$sender});
    $lead = leadOf($this->{$client});

    signedRequest($key, 'POST', '/api/v1/lms/events', assignedEvent($lead, 1, '7', 'Priya'))->assertAccepted();

    expect($lead->fresh()->lmsState?->assignee_name)->toBe($isApplied ? 'Priya' : null)
        ->and(InboundMessage::query()->sole()->status)->toBe($isApplied ? InboundStatus::Processed : InboundStatus::Rejected)
        ->and(Alert::query()->where('key', 'lms.foreign_lead')->exists())->toBe(! $isApplied);
})->with([
    'the client\'s own LMS about its lead' => ['acme', 'acme', true],
    'the client\'s own LMS about another client\'s lead' => ['acme', 'birla', false],
    'the organization\'s LMS about a lead of a client with its own' => ['agency', 'acme', false],
    'the organization\'s LMS about another client\'s lead' => ['agency', 'birla', true],
    'a key limited to a client without an LMS, about its lead' => ['birla', 'birla', true],
    'a key limited to a client without an LMS, about another\'s lead' => ['birla', 'acme', false],
    'a key limited to a client without an LMS, about the lead of another without' => ['birla', 'cipla', false],
]);

it('keeps the events of two LMSs apart when their ids are the same', function () {
    $acmeLead = leadOf($this->acme);
    $birlaLead = leadOf($this->birla);

    signedRequest(issueApiClient(ApiClientKind::Lms), 'POST', '/api/v1/lms/events', assignedEvent($birlaLead, 1, '7', 'Ravi', '1001'))->assertJson(['accepted' => ['1001']]);
    signedRequest(issueApiClient(ApiClientKind::Lms, workspace: $this->acme), 'POST', '/api/v1/lms/events', assignedEvent($acmeLead, 1, '7', 'Priya', '1001'))->assertJson(['accepted' => ['1001']]);

    expect($birlaLead->fresh()->lmsState->assignee_name)->toBe('Ravi')
        ->and($acmeLead->fresh()->lmsState->assignee_name)->toBe('Priya')
        ->and(LmsEmployee::query()->orderBy('lms_scope')->get(['lms_scope', 'lms_employee_id', 'name'])->toArray())->toBe([
            ['lms_scope' => 0, 'lms_employee_id' => '7', 'name' => 'Ravi'],
            ['lms_scope' => $this->acme->id, 'lms_employee_id' => '7', 'name' => 'Priya'],
        ]);
});

it('asks the lead\'s own LMS who may work it, and records the teams it names for its own employees', function () {
    foreach ([[$this->acme->id, '7', 'Old'], [0, '7', 'Old'], [$this->acme->id, '8', 'Old'], [0, '8', 'South']] as [$scope, $id, $team]) {
        LmsEmployee::query()->create(['lms_scope' => $scope, 'lms_employee_id' => $id, 'name' => 'Employee '.$id, 'team' => $team]);
    }

    $this->acmeLms->update(['settings' => ['assignment_api' => true]]);
    Http::fake(['https://acme-lms.example.test/*' => Http::response(['candidates' => [['lms_employee_id' => '7', 'name' => 'Priya', 'is_available' => true, 'team' => 'North'], ['lms_employee_id' => '8', 'name' => 'Zara', 'is_available' => true, 'team' => 'South']]])]);

    expect(app(CandidateDirectory::class)->for(leadOf($this->acme))->candidates)->toHaveCount(2)
        ->and(app(CandidateDirectory::class)->for(leadOf($this->birla))->problem)->toContain('contract L6')
        ->and(LmsEmployee::query()->orderBy('id')->pluck('team')->all())->toBe(['North', 'Old', 'South', 'South']);

    // The organization's employee 7 joins the team Acme's is in already.
    $this->agencyLms->update(['settings' => ['assignment_api' => true]]);
    Http::fake(['https://lms.example.test/*' => Http::response(['candidates' => [['lms_employee_id' => '7', 'name' => 'Ravi', 'is_available' => true, 'team' => 'North']]])]);

    expect(app(CandidateDirectory::class)->for(leadOf($this->birla))->candidates)->toHaveCount(1)
        ->and(LmsEmployee::query()->orderBy('id')->pluck('team')->all())->toBe(['North', 'North', 'South', 'South']);
});

it('offers a simulated LMS\'s own employees only, with the leads they hold there', function () {
    $this->agencyLms->update(['provider' => IntegrationProvider::Simulated]);
    $this->acmeLms->update(['provider' => IntegrationProvider::Simulated]);

    foreach ([[0, '7'], [$this->acme->id, '7'], [$this->acme->id, '8']] as [$scope, $id]) {
        LmsEmployee::query()->create(['lms_scope' => $scope, 'lms_employee_id' => $id, 'name' => 'Employee '.$id]);
    }

    foreach ([0, 0, $this->acme->id] as $scope) {
        $lead = leadOf($this->birla, ['lms_record_id' => '1', 'lms_scope' => $scope]);
        $lead->lmsState()->create(['assignee_lms_id' => '7']);
        $lead->distributionDecisions()->create(['strategy' => DistributionStrategy::Fcfs, 'outcome' => DecisionOutcome::Confirmed, 'confirmed_lms_employee_id' => '7', 'decided_at' => now(), 'resolved_at' => now()]);
    }

    $listed = fn (Workspace $client): array => array_map(
        fn (AssignmentCandidate $candidate): array => [$candidate->lmsEmployeeId, $candidate->activeLeads, $candidate->assignedToday],
        app(CandidateDirectory::class)->for(leadOf($client))->candidates,
    );

    expect($listed($this->birla))->toBe([['7', 2, 2]])
        ->and($listed($this->acme))->toBe([['7', 1, 1], ['8', 0, 0]]);
});

it('judges an employee by the results in their own LMS', function () {
    foreach ([[0, true], [0, true], [$this->acme->id, false]] as [$scope, $isDisbursed]) {
        leadOf($this->birla, ['lms_record_id' => '1', 'lms_scope' => $scope])->lmsState()->create(['assignee_lms_id' => '7', 'disbursed_at' => $isDisbursed ? now() : null]);
    }

    expect(PerformanceHistory::load(30, 1)->byEmployee)->toBe([7 => ['assigned' => 2, 'approved' => 0, 'disbursed' => 2]])
        ->and(PerformanceHistory::load(30, 1, lmsScope: $this->acme->id)->byEmployee)->toBe([7 => ['assigned' => 1, 'approved' => 0, 'disbursed' => 0]]);

    $policy = DistributionPolicy::factory()->weighted(['conversion_rate' => 100])->create();
    $policy->currentVersion->update(['settings' => [...$policy->currentVersion->settings, 'minimum_sample' => 1]]);
    $rate = fn (Workspace $client): float => app(WeightedStrategy::class)->rank([new AssignmentCandidate('7', 'Employee 7')], new RoutingContext(leadOf($client), $policy->currentVersion))['snapshot'][0]['factors']['conversion_rate'];

    expect($rate($this->birla))->toBe(100.0)
        ->and($rate($this->acme))->toBe(0.0);
});

it('lets the team record progress while the client\'s own LMS is off, whatever the organization\'s', function () {
    $recorder = app(SalesOutcomeRecorder::class);

    expect($recorder->canRecord(leadOf($this->acme)))->toBeFalse();

    $this->acmeLms->update(['is_enabled' => false]);

    expect($recorder->canRecord(leadOf($this->acme)))->toBeTrue()
        ->and($recorder->canRecord(leadOf($this->birla)))->toBeFalse();
});

it('asks the lead\'s own LMS for its state when a held event has waited long enough', function () {
    $lead = leadOf($this->acme, ['lms_record_id' => '12', 'lms_scope' => $this->acme->id]);
    Http::fake(['https://acme-lms.example.test/*' => Http::response(['lms_record_id' => '12', 'state' => ['assignee' => ['lms_employee_id' => '7', 'name' => 'Priya']]])]);
    signedRequest(issueApiClient(ApiClientKind::Lms, workspace: $this->acme), 'POST', '/api/v1/lms/events', [...assignedEvent($lead, 3, '7', 'Priya'), 'event_type' => 'lead.follow_up_recorded', 'data' => []])->assertAccepted();

    $this->agencyLms->update(['is_enabled' => false]);
    $this->travel((int) config('fynnhub.lms.event_gap_wait_minutes') + 1)->minutes();
    $this->artisan('fynnhub:lms-release-held')->assertSuccessful();

    expect(lmsCalls())->toBe(['acme-lms.example.test acme-key'])
        ->and($lead->fresh()->lmsState)
        ->assignee_name->toBe('Priya')
        ->last_sequence->toBe(3);
});

it('compares each LMS on its own, only for the leads that belong with it', function () {
    $acmeLead = leadOf($this->acme, ['lms_record_id' => '12', 'lms_scope' => $this->acme->id]);
    $birlaLead = leadOf($this->birla, ['lms_record_id' => '12']);
    $listed = fn (Lead $lead, string $name): array => ['central_lead_id' => $lead->central_lead_id, 'lms_record_id' => '12', 'sequence' => 1, 'state' => ['assignee' => ['lms_employee_id' => '7', 'name' => $name]]];
    Http::fake([
        'https://acme-lms.example.test/*/events*' => Http::response(['data' => [assignedEvent($acmeLead, 1, '7', 'Priya', '1001')]]),
        'https://lms.example.test/*/events*' => Http::response(['data' => [assignedEvent($birlaLead, 1, '7', 'Ravi', '1001')]]),
        // Acme's LMS also names another client's lead: it may not touch it.
        'https://acme-lms.example.test/*' => Http::response(['data' => [$listed($acmeLead, 'Priya'), $listed($birlaLead, 'Intruder')], 'next_cursor' => null]),
        'https://lms.example.test/*' => Http::response(['data' => [$listed($birlaLead, 'Ravi')], 'next_cursor' => null]),
    ]);

    RunLmsReconciliation::dispatchSync();

    expect($acmeLead->fresh()->lmsState->assignee_name)->toBe('Priya')
        ->and($birlaLead->fresh()->lmsState->assignee_name)->toBe('Ravi')
        ->and(ReconciliationRun::query()->orderBy('id')->get(['workspace_id', 'status', 'checked', 'mismatches', 'updated'])->toArray())->toBe([
            ['workspace_id' => null, 'status' => 'completed', 'checked' => 1, 'mismatches' => 1, 'updated' => 1],
            ['workspace_id' => $this->acme->id, 'status' => 'completed', 'checked' => 2, 'mismatches' => 2, 'updated' => 1],
        ])
        ->and(ReconciliationRun::query()->latest('id')->first()->items()->where('issue', 'belongs_with_another_lms')->sole()->lead_id)->toBe($birlaLead->id)
        ->and(InboundMessage::query()->where('channel', InboundChannel::LmsEvent)->count())->toBe(2);
});

it('continues each LMS\'s comparison from its own last one, and alerts about that LMS only', function () {
    $this->freezeTime();
    Http::fake([
        'https://lms.example.test/*' => Http::response(['data' => [], 'next_cursor' => null]),
        'https://acme-lms.example.test/*' => Http::sequence([Http::response(['message' => 'Down'], 500), Http::response(['data' => [], 'next_cursor' => null])]),
    ]);

    $this->artisan('fynnhub:lms-reconcile')->assertFailed();
    $alert = Alert::query()->sole();

    expect($alert)
        ->key->toBe('lms.reconciliation_failed.client.'.$this->acme->id)
        ->title->toBe('LMS reconciliation failed (Acme)')
        ->status->toBe(AlertStatus::Open);

    $this->travel(2)->hours();
    $this->artisan('fynnhub:lms-reconcile')->assertSuccessful();

    $since = Http::recorded()->map(fn (array $pair): string => parse_url($pair[0]->url(), PHP_URL_HOST).' '.$pair[0]['updated_since'])->slice(2)->values()->all();

    expect($since)->toBe([
        'lms.example.test '.now()->subHours(3)->utc()->toIso8601ZuluString(),
        'acme-lms.example.test '.now()->subDays(7)->utc()->toIso8601ZuluString(),
    ])->and($alert->fresh()->status)->toBe(AlertStatus::Resolved);
});

it('compares the LMSs that are on, and records one skipped run when none is', function () {
    connectWebsite('https://agency.example.test/status');
    $this->agencyLms->update(['is_enabled' => false]);
    Http::fake(['https://acme-lms.example.test/*' => Http::response(['data' => [], 'next_cursor' => null])]);

    expect(app(LmsReconciler::class)->runAll()->pluck('status', 'workspace_id')->all())->toBe([$this->acme->id => 'completed']);

    $this->acmeLms->update(['is_enabled' => false]);

    expect(app(LmsReconciler::class)->runAll()->pluck('status')->all())->toBe(['skipped'])
        ->and(ReconciliationRun::query()->count())->toBe(2);
});

it('reports a failed comparison also when a later one succeeds', function () {
    Http::fake([
        'https://lms.example.test/*' => Http::response(['message' => 'Down'], 500),
        'https://acme-lms.example.test/*' => Http::response(['data' => [], 'next_cursor' => null]),
    ]);

    $this->artisan('fynnhub:lms-reconcile')->assertFailed();

    expect(ReconciliationRun::query()->orderBy('id')->pluck('status')->all())->toBe(['failed', 'completed']);
});

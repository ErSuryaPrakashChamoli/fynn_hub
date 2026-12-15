<?php

use App\Enums\ApiClientKind;
use App\Enums\ConsentChannel;
use App\Enums\ConsentPurpose;
use App\Enums\ConsentStatus;
use App\Enums\DistributionStatus;
use App\Enums\LmsMilestone;
use App\Enums\LmsOutcome;
use App\Enums\MarketingMessageStatus;
use App\Enums\MessageChannel;
use App\Enums\Plan;
use App\Enums\SkipReason;
use App\Enums\StatusHistoryKind;
use App\Enums\UserRole;
use App\Enums\WorkflowRunStatus;
use App\Enums\WorkflowStatus;
use App\Enums\WorkflowTrigger;
use App\Enums\WorkspaceAccess;
use App\Jobs\AdvanceWorkflowRun;
use App\Jobs\EnrollLeadInWorkflows;
use App\Mail\MarketingEmail;
use App\Models\AuditLog;
use App\Models\ConsentRecord;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\MarketingMessage;
use App\Models\MessageTemplate;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowRun;
use App\Models\Workspace;
use App\Services\Leads\LeadTimeline;
use App\Services\Marketing\Workflows\WorkflowEngine;
use App\Services\Marketing\Workflows\WorkflowManager;
use Carbon\CarbonImmutable;
use Database\Seeders\LeadSourceSeeder;
use Database\Seeders\LoanProductSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Mail::fake();
    $this->manager = User::factory()->role(UserRole::AccountManager)->create();
});

/**
 * @param  array<string, mixed>  $attributes
 */
function activeWorkflow(array $attributes = []): Workflow
{
    return Workflow::factory()->active()->create($attributes);
}

function marketingYes(Lead $lead, ConsentChannel $channel = ConsentChannel::Email): Lead
{
    ConsentRecord::factory()->create(['contact_id' => $lead->contact_id, 'purpose' => ConsentPurpose::Marketing, 'channel' => $channel, 'status' => ConsentStatus::Granted, 'captured_at' => now()->subDay()]);

    return $lead;
}

function runFor(Workflow $workflow, Lead $lead): WorkflowRun
{
    return WorkflowRun::query()->where('workflow_id', $workflow->id)->where('lead_id', $lead->id)->sole();
}

function advanceRun(WorkflowRun $run): WorkflowRun
{
    app(WorkflowEngine::class)->advance($run);

    return $run->fresh();
}

it('starts a workflow when a lead arrives, once, for leads matching its entry rules', function () {
    Queue::fake();
    $workflow = activeWorkflow(['entry_rules' => ['min_quality_score' => 50]]);
    Workflow::factory()->create();
    activeWorkflow(['workspace_id' => Workspace::factory()->create()->id]);
    $good = Lead::factory()->create(['quality_score' => 80]);
    $weak = Lead::factory()->create(['quality_score' => 20]);
    $timeline = app(LeadTimeline::class);

    foreach ([$good, $weak, $good] as $lead) {
        $timeline->record($lead, StatusHistoryKind::Intake, 'Lead received', null, 'received');
    }

    Queue::assertPushed(EnrollLeadInWorkflows::class, 3);
    foreach (Queue::pushed(EnrollLeadInWorkflows::class) as $job) {
        $job->handle(app(WorkflowEngine::class));
    }

    expect(WorkflowRun::query()->sole())
        ->workflow_id->toBe($workflow->id)
        ->lead_id->toBe($good->id)
        ->status->toBe(WorkflowRunStatus::Active)
        ->history->{0}->note->toBe('Started: a new lead arrives');
    Queue::assertPushed(AdvanceWorkflowRun::class, 1);
});

it('starts workflows on the step a lead reaches or the outcome it gets', function (StatusHistoryKind $kind, string $to, WorkflowTrigger $trigger, ?string $value, bool $starts) {
    $workflow = activeWorkflow(['trigger' => $trigger, 'trigger_value' => $value]);
    $lead = Lead::factory()->create();

    app(LeadTimeline::class)->record($lead, $kind, 'Changed', null, $to);

    expect($workflow->runs()->count())->toBe($starts ? 1 : 0);
})->with([
    'the step it waits for' => [StatusHistoryKind::Lms, 'qualified', WorkflowTrigger::MilestoneReached, 'qualified', true],
    'another step' => [StatusHistoryKind::Lms, 'contacted', WorkflowTrigger::MilestoneReached, 'qualified', false],
    'accepted by the LMS' => [StatusHistoryKind::Distribution, DistributionStatus::Delivered->value, WorkflowTrigger::MilestoneReached, 'lms_accepted', true],
    'the outcome it waits for' => [StatusHistoryKind::Lms, 'not_interested', WorkflowTrigger::OutcomeRecorded, 'not_interested', true],
    'any outcome' => [StatusHistoryKind::Lms, 'carry_forward', WorkflowTrigger::OutcomeRecorded, null, true],
    'a reopened lead is no outcome' => [StatusHistoryKind::Lms, 'reopened', WorkflowTrigger::OutcomeRecorded, null, false],
    'an outcome is not a step' => [StatusHistoryKind::Lms, 'dropped', WorkflowTrigger::MilestoneReached, 'qualified', false],
]);

it('queues enrolment only for a change an active workflow waits for', function (WorkflowTrigger $trigger, ?string $value, string $to, bool $queued) {
    Queue::fake();
    activeWorkflow(['trigger' => $trigger, 'trigger_value' => $value]);

    app(LeadTimeline::class)->record(Lead::factory()->create(), StatusHistoryKind::Intake, 'Changed', null, $to);

    Queue::assertPushed(EnrollLeadInWorkflows::class, $queued ? 1 : 0);
})->with([
    'a new lead' => [WorkflowTrigger::LeadReceived, null, 'received', true],
    'nothing waits for new leads' => [WorkflowTrigger::MilestoneReached, 'qualified', 'received', false],
    'a correction is not a new lead' => [WorkflowTrigger::LeadReceived, null, 'corrected', false],
]);

it('starts no workflow for an organization whose plan has no marketing automation', function () {
    Queue::fake();
    $this->organization->update(['plan' => Plan::Trial]);
    activeWorkflow();

    app(LeadTimeline::class)->record(Lead::factory()->create(), StatusHistoryKind::Intake, 'Lead received', null, 'received');

    Queue::assertNothingPushed();
});

it('waits between messages and sends each once, with the campaign rules', function () {
    $first = MessageTemplate::factory()->create(['subject' => 'Welcome {{first_name}}']);
    $second = MessageTemplate::factory()->create(['subject' => 'Still looking?']);
    $workflow = activeWorkflow(['steps' => [
        ['type' => 'send', 'message_template_id' => $first->id],
        ['type' => 'wait', 'amount' => 2, 'unit' => 'days'],
        ['type' => 'send', 'message_template_id' => $second->id],
    ]]);
    $lead = marketingYes(Lead::factory()->create());

    [$run] = app(WorkflowEngine::class)->enroll($lead, WorkflowTrigger::LeadReceived);
    $run = $run->fresh();

    expect($run)->step->toBe(2)->status->toBe(WorkflowRunStatus::Active)
        ->and($run->next_run_at->diffInHours(now()->addDays(2), absolute: true))->toBeLessThan(1);
    Mail::assertSent(MarketingEmail::class, 1);

    expect(advanceRun($run)->step)->toBe(2);
    $this->travelTo($run->next_run_at);
    $run = advanceRun($run);

    expect($run)->status->toBe(WorkflowRunStatus::Completed)->end_reason->toBe('All steps done.')
        ->and(collect($run->history)->pluck('note')->all())->toMatchArray([
            1 => 'Sent "'.$first->name.'".',
            3 => 'Sent "'.$second->name.'".',
            4 => 'All steps done.',
        ])
        ->and(MarketingMessage::query()->where('workflow_run_id', $run->id)->pluck('workflow_step')->all())->toBe([0, 2]);
    Mail::assertSent(MarketingEmail::class, 2);

    $run->forceFill(['status' => WorkflowRunStatus::Active, 'step' => 0, 'next_run_at' => now()])->save();
    advanceRun($run);
    Mail::assertSent(MarketingEmail::class, 2);
});

it('goes on without the message when the person has not agreed to marketing', function () {
    $workflow = activeWorkflow(['steps' => [['type' => 'send', 'message_template_id' => MessageTemplate::factory()->create()->id]]]);

    [$run] = app(WorkflowEngine::class)->enroll(Lead::factory()->create(), WorkflowTrigger::LeadReceived);

    expect($run->fresh())->status->toBe(WorkflowRunStatus::Completed)
        ->history->{1}->note->toBe('Not sent: no marketing consent.')
        ->and(MarketingMessage::query()->sole()->skip_reason)->toBe(SkipReason::NoConsent);
    Mail::assertNothingSent();
});

it('sends no template that is switched off or another client\'s when the step comes', function (Closure $template) {
    activeWorkflow(['steps' => [['type' => 'send', 'message_template_id' => $template()->id]]]);

    [$run] = app(WorkflowEngine::class)->enroll(marketingYes(Lead::factory()->create()), WorkflowTrigger::LeadReceived);

    expect($run->fresh())->status->toBe(WorkflowRunStatus::Completed)
        ->history->{1}->note->toBe('Not sent: the template is missing or switched off.');
    Mail::assertNothingSent();
})->with([
    'switched off' => [fn () => MessageTemplate::factory()->create(['is_active' => false])],
    'another client\'s' => [fn () => MessageTemplate::factory()->create(['workspace_id' => Workspace::factory()->create()->id])],
]);

it('holds a text message until the morning', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 23:00', 'Asia/Kolkata'));
    $template = MessageTemplate::factory()->create(['channel' => MessageChannel::Sms, 'subject' => null]);
    $workflow = activeWorkflow(['steps' => [['type' => 'send', 'message_template_id' => $template->id]]]);
    $lead = marketingYes(Lead::factory()->create(), ConsentChannel::Sms);

    [$run] = app(WorkflowEngine::class)->enroll($lead, WorkflowTrigger::LeadReceived);
    $run = $run->fresh();

    expect($run->step)->toBe(0)
        ->and($run->next_run_at->setTimezone('Asia/Kolkata')->format('Y-m-d H:i'))->toBe('2026-12-16 09:00');

    $this->travelTo($run->next_run_at);

    expect(advanceRun($run))->status->toBe(WorkflowRunStatus::Completed)
        ->history->{1}->note->toBe('Sending failed: No SMS provider is connected.');
});

it('branches on a condition, only forwards', function (LmsMilestone $milestone, WorkflowRunStatus $status, array $notes, bool $waits) {
    $this->freezeTime();
    $workflow = activeWorkflow(['steps' => [
        ['type' => 'condition', 'rules' => ['min_milestone' => 'qualified'], 'then' => 3, 'else' => 'stop'],
        ['type' => 'notify', 'user_ids' => [$this->manager->id], 'message' => 'Skipped when qualified'],
        ['type' => 'wait', 'amount' => 1, 'unit' => 'days'],
    ]]);

    [$run] = app(WorkflowEngine::class)->enroll(Lead::factory()->create(['lms_milestone' => $milestone]), WorkflowTrigger::LeadReceived);

    expect($run->fresh())->status->toBe($status)
        ->and(collect($run->fresh()->history)->pluck('note')->slice(1)->values()->all())->toBe($waits ? [...$notes, 'Waiting until '.CarbonImmutable::now()->addDay()->setTimezone('Asia/Kolkata')->format('d M Y, H:i').'.'] : $notes)
        ->and(DatabaseNotification::query()->count())->toBe(0);
})->with([
    'qualified' => [LmsMilestone::Approved, WorkflowRunStatus::Active, ['Condition met: on to step 3.'], true],
    'not yet' => [LmsMilestone::Contacted, WorkflowRunStatus::Completed, ['Condition not met: the workflow ends here.'], false],
]);

it('leaves the workflow when the lead matches its exit rules', function () {
    $workflow = activeWorkflow(['exit_rules' => ['outcomes' => [LmsOutcome::NotInterested->value]], 'steps' => [
        ['type' => 'wait', 'amount' => 1, 'unit' => 'hours'],
        ['type' => 'send', 'message_template_id' => MessageTemplate::factory()->create()->id],
    ]]);
    $lead = marketingYes(Lead::factory()->create());
    [$run] = app(WorkflowEngine::class)->enroll($lead, WorkflowTrigger::LeadReceived);

    $lead->forceFill(['lms_outcome' => LmsOutcome::NotInterested])->save();
    $this->travel(61)->minutes();

    expect(advanceRun($run))->status->toBe(WorkflowRunStatus::Exited)->end_reason->toBe('The lead matched the exit rules.');

    $lead->forceFill(['lms_outcome' => null])->save();

    expect(advanceRun($run))->status->toBe(WorkflowRunStatus::Exited);
    Mail::assertNothingSent();
});

it('notifies the chosen team members who can still see the lead', function () {
    $restricted = User::factory()->role(UserRole::AccountManager, $this->organization, WorkspaceAccess::Selected)->create();
    $restricted->memberships()->sole()->workspaces()->sync([Workspace::factory()->create()->id]);
    User::factory()->role(UserRole::Operations)->create();
    $workflow = activeWorkflow(['name' => 'Hot leads', 'steps' => [['type' => 'notify', 'user_ids' => [$this->manager->id, $restricted->id], 'message' => 'Call within the hour']]]);
    $lead = Lead::factory()->create(['customer_name' => 'Kiran Shah']);

    [$run] = app(WorkflowEngine::class)->enroll($lead, WorkflowTrigger::LeadReceived);

    $notification = DatabaseNotification::query()->sole();
    expect($notification->notifiable_id)->toBe($this->manager->id)
        ->and($notification->data['title'])->toBe('Hot leads: '.$lead->reference)
        ->and($notification->data['body'])->toBe('Kiran Shah — Call within the hour')
        ->and($notification->data['actions'][0]['url'])->toContain('/leads/'.$lead->getRouteKey())
        ->and($run->fresh()->history[1]['note'])->toBe('Notified '.$this->manager->name.'.');
});

it('pauses and resumes runs; archiving stops them and their waiting messages', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 23:00', 'Asia/Kolkata'));
    $template = MessageTemplate::factory()->create(['channel' => MessageChannel::Sms]);
    $workflow = activeWorkflow(['steps' => [['type' => 'wait', 'amount' => 1, 'unit' => 'hours'], ['type' => 'send', 'message_template_id' => $template->id]]]);
    $lead = marketingYes(Lead::factory()->create(), ConsentChannel::Sms);
    [$run] = app(WorkflowEngine::class)->enroll($lead, WorkflowTrigger::LeadReceived);
    $manager = app(WorkflowManager::class);

    $manager->pause($workflow, $this->manager);
    $this->travel(2)->hours();
    expect(advanceRun($run))->step->toBe(1)->status->toBe(WorkflowRunStatus::Active)
        ->and(MarketingMessage::query()->exists())->toBeFalse();

    Workflow::query()->whereKey($workflow->id)->update(['status' => WorkflowStatus::Active]);
    expect(advanceRun($run))->step->toBe(1)
        ->and(MarketingMessage::query()->sole()->status)->toBe(MarketingMessageStatus::Queued);

    $manager->archive($workflow->fresh(), $this->manager);

    expect($run->fresh())->status->toBe(WorkflowRunStatus::Stopped)->end_reason->toBe('The workflow was archived.')
        ->and(MarketingMessage::query()->sole())->status->toBe(MarketingMessageStatus::Skipped)->skip_reason->toBe(SkipReason::Cancelled)
        ->and(AuditLog::query()->where('action', 'workflow.archived')->sole()->description)->toContain('1 run(s) stopped');
});

it('takes at most 25 steps in one go and picks the run up a minute later', function () {
    activeWorkflow(['steps' => array_fill(0, 30, ['type' => 'condition', 'rules' => ['open_only' => true], 'then' => 'next', 'else' => 'next'])]);

    [$run] = app(WorkflowEngine::class)->enroll(Lead::factory()->create(), WorkflowTrigger::LeadReceived);
    $run = $run->fresh();

    expect($run)->step->toBe(WorkflowEngine::StepsPerTurn)->status->toBe(WorkflowRunStatus::Active)
        ->and($run->next_run_at->isFuture())->toBeTrue();

    $this->travel(1)->minutes();

    expect(advanceRun($run))->status->toBe(WorkflowRunStatus::Completed);
});

it('keeps the latest 100 entries of a run\'s history', function () {
    $workflow = activeWorkflow();
    $run = WorkflowRun::query()->create([
        'workspace_id' => $workflow->workspace_id,
        'workflow_id' => $workflow->id,
        'lead_id' => Lead::factory()->create()->id,
        'status' => WorkflowRunStatus::Active,
        'step' => 0,
        'next_run_at' => now(),
        'started_at' => now(),
        'history' => array_map(fn (int $entry): array => ['step' => null, 'at' => now()->toIso8601String(), 'note' => "Entry {$entry}"], range(1, 100)),
    ]);

    $history = advanceRun($run)->history;

    expect($history)->toHaveCount(WorkflowEngine::HistoryLimit)
        ->and($history[0]['note'])->toBe('Entry 2')
        ->and($history[99]['note'])->toStartWith('Waiting until');
});

it('switches a workflow on only when it can run', function (Closure $steps, ?string $problem) {
    $workflow = Workflow::factory()->create(['steps' => $steps()]);

    if ($problem !== null) {
        expect(fn () => app(WorkflowManager::class)->activate($workflow, $this->manager))->toThrow(ValidationException::class, $problem)
            ->and($workflow->fresh()->status)->toBe(WorkflowStatus::Draft);

        return;
    }

    app(WorkflowManager::class)->activate($workflow, $this->manager);

    expect($workflow->fresh())->status->toBe(WorkflowStatus::Active)->activated_at->not->toBeNull()
        ->and(AuditLog::query()->where('action', 'workflow.activated')->exists())->toBeTrue()
        ->and(fn () => app(WorkflowManager::class)->activate($workflow->fresh(), $this->manager))->toThrow(ValidationException::class, 'Only a draft or paused workflow can be switched on.');
})->with([
    'ready' => [fn () => [['type' => 'send', 'message_template_id' => MessageTemplate::factory()->create()->id]], null],
    'no steps' => [fn () => [], 'Add at least one step.'],
    'template switched off' => [fn () => [['type' => 'send', 'message_template_id' => MessageTemplate::factory()->create(['is_active' => false])->id]], 'Step 1: the template is switched off.'],
    'email without a subject' => [fn () => [['type' => 'send', 'message_template_id' => MessageTemplate::factory()->create(['subject' => null])->id]], 'Step 1: an email template needs a subject.'],
    'no SMS provider' => [fn () => [['type' => 'wait', 'amount' => 1, 'unit' => 'days'], ['type' => 'send', 'message_template_id' => MessageTemplate::factory()->create(['channel' => MessageChannel::Sms])->id]], 'Step 2: no SMS provider is connected.'],
]);

it('queues the runs whose next step is due, for active workflows', function () {
    Queue::fake();
    $active = activeWorkflow();
    $paused = Workflow::factory()->create(['status' => WorkflowStatus::Paused]);
    $make = fn (Workflow $workflow, array $attributes) => WorkflowRun::query()->create(['workspace_id' => $workflow->workspace_id, 'workflow_id' => $workflow->id, 'lead_id' => Lead::factory()->create()->id, 'status' => WorkflowRunStatus::Active, 'next_run_at' => now()->subMinute(), 'started_at' => now(), ...$attributes]);
    $due = $make($active, []);
    $make($active, ['next_run_at' => now()->addMinute()]);
    $make($active, ['status' => WorkflowRunStatus::Completed]);
    $make($paused, []);

    $this->artisan('fynnhub:workflows-run')->assertSuccessful();

    Queue::assertPushed(AdvanceWorkflowRun::class, 1);
    Queue::assertPushed(AdvanceWorkflowRun::class, fn (AdvanceWorkflowRun $job): bool => $job->runId === $due->id && $job->organizationId === $this->organization->id);
});

it('queues no runs for an organization whose plan has no marketing automation', function () {
    Queue::fake();
    $workflow = activeWorkflow();
    WorkflowRun::query()->create(['workspace_id' => $workflow->workspace_id, 'workflow_id' => $workflow->id, 'lead_id' => Lead::factory()->create()->id, 'status' => WorkflowRunStatus::Active, 'next_run_at' => now()->subMinute(), 'started_at' => now()]);
    $this->organization->update(['plan' => Plan::Trial]);

    $this->artisan('fynnhub:workflows-run')->assertSuccessful();

    Queue::assertNothingPushed();
});

it('welcomes a partner\'s lead who agreed to marketing, from intake to inbox', function () {
    $this->seed([LeadSourceSeeder::class, LoanProductSeeder::class]);
    $source = LeadSource::findByCode('dsa');
    $source->update(['is_active' => true]);
    $template = MessageTemplate::factory()->create(['subject' => 'Welcome, {{first_name}}', 'body' => 'Thanks for your {{product}} enquiry {{reference}}.']);
    activeWorkflow(['steps' => [['type' => 'send', 'message_template_id' => $template->id], ['type' => 'wait', 'amount' => 3, 'unit' => 'days']]]);
    $payload = jsonFixture('partner/lead');
    $payload['consent']['marketing'] = true;

    signedRequest(issueApiClient(ApiClientKind::Partner, $source), 'POST', '/api/v1/leads', $payload)->assertCreated();

    $lead = Lead::query()->sole();
    Mail::assertSent(MarketingEmail::class, fn (MarketingEmail $mail): bool => $mail->hasTo('vikram.singh@example.com')
        && $mail->subjectLine === 'Welcome, Vikram'
        && $mail->body === 'Thanks for your Home Loan enquiry '.$lead->reference.'.');
    expect(WorkflowRun::query()->sole())->lead_id->toBe($lead->id)->step->toBe(2)->status->toBe(WorkflowRunStatus::Active);
});

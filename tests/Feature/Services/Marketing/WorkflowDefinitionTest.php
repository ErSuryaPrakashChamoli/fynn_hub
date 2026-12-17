<?php

use App\Enums\Plan;
use App\Enums\UserRole;
use App\Enums\WorkflowTrigger;
use App\Enums\WorkspaceAccess;
use App\Models\MessageTemplate;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Marketing\Workflows\WorkflowDefinition;
use App\Services\Platform\WorkspaceManager;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->workspace = app(WorkspaceManager::class)->defaultFor($this->organization->id);
    $this->template = MessageTemplate::factory()->create(['name' => 'Welcome']);
    $this->member = User::factory()->role(UserRole::AccountManager)->create(['name' => 'Asha Rao']);
});

/**
 * @param  list<array<string, mixed>>  $steps
 * @param  array<string, mixed>  $data
 */
function workflowDefinition(array $steps, array $data = []): array
{
    return WorkflowDefinition::check(['trigger' => 'lead_received', 'steps' => $steps, ...$data], test()->workspace->id);
}

it('keeps a valid definition, tidied', function () {
    $definition = workflowDefinition([
        ['type' => 'send', 'message_template_id' => (string) $this->template->id],
        ['type' => 'wait', 'amount' => '2', 'unit' => 'days'],
        ['type' => 'condition', 'rules' => ['open_only' => true, 'cities' => []], 'then' => '4', 'else' => 'stop'],
        ['type' => 'notify', 'user_ids' => [(string) $this->member->id, $this->member->id], 'message' => '  Call them today  '],
    ], ['entry_rules' => ['min_quality_score' => '50'], 'trigger_value' => 'qualified']);

    expect($definition)->toBe([
        'trigger' => WorkflowTrigger::LeadReceived,
        'trigger_value' => null,
        'entry_rules' => ['min_quality_score' => 50],
        'exit_rules' => [],
        'steps' => [
            ['type' => 'send', 'message_template_id' => $this->template->id],
            ['type' => 'wait', 'amount' => 2, 'unit' => 'days'],
            ['type' => 'condition', 'rules' => ['open_only' => true], 'then' => 'next', 'else' => 'stop'],
            ['type' => 'notify', 'user_ids' => [$this->member->id], 'message' => 'Call them today'],
        ],
    ]);
});

it('refuses definitions that cannot run', function (Closure $steps, array $data, string $message) {
    expect(fn () => workflowDefinition($steps(), $data))->toThrow(ValidationException::class, $message);
})->with([
    'no steps' => [fn () => [], [], 'Add at least one step.'],
    'too many steps' => [fn () => array_fill(0, 21, ['type' => 'wait', 'amount' => 1, 'unit' => 'days']), [], 'A workflow has at most 20 steps.'],
    'unknown step' => [fn () => [['type' => 'webhook']], [], 'Step 1: unknown step.'],
    'wait too short' => [fn () => [['type' => 'wait', 'amount' => 4, 'unit' => 'minutes']], [], 'Step 1: wait between 5 minutes and 365 days.'],
    'wait too long' => [fn () => [['type' => 'wait', 'amount' => 366, 'unit' => 'days']], [], 'Step 1: wait between 5 minutes and 365 days.'],
    'wait without a unit' => [fn () => [['type' => 'wait', 'amount' => 3, 'unit' => 'weeks']], [], 'Step 1: say how long to wait.'],
    'another client\'s template' => [fn () => [['type' => 'send', 'message_template_id' => MessageTemplate::factory()->create(['workspace_id' => Workspace::factory()->create()->id])->id]], [], 'Step 1: choose one of this client\'s message templates.'],
    'jump backwards' => [fn () => [['type' => 'wait', 'amount' => 1, 'unit' => 'days'], ['type' => 'condition', 'rules' => ['open_only' => true], 'then' => 1, 'else' => 'next']], [], 'Step 2: the last step can only continue'],
    'jump to itself' => [fn () => [['type' => 'condition', 'rules' => ['open_only' => true], 'then' => 1, 'else' => 'next'], ['type' => 'wait', 'amount' => 1, 'unit' => 'days']], [], 'Step 1: a condition can go on to the next step, end, or jump forward to step 2.'],
    'jump past the end' => [fn () => [['type' => 'condition', 'rules' => ['open_only' => true], 'then' => 3, 'else' => 'next'], ['type' => 'wait', 'amount' => 1, 'unit' => 'days']], [], 'Step 1: a condition can go on to the next step, end, or jump forward to step 2.'],
    'condition without rules' => [fn () => [['type' => 'condition', 'rules' => [], 'then' => 'next', 'else' => 'stop']], [], 'Step 1: set at least one rule to check.'],
    'impossible condition' => [fn () => [['type' => 'condition', 'rules' => ['open_only' => true, 'outcomes' => ['dropped']], 'then' => 'next', 'else' => 'stop']], [], 'Step 1: an audience cannot both'],
    'notify nobody' => [fn () => [['type' => 'notify', 'user_ids' => [], 'message' => 'Hi']], [], 'Step 1: choose team members who can see this client\'s leads.'],
    'notify without a message' => [fn () => [['type' => 'notify', 'user_ids' => [test()->member->id], 'message' => ' ']], [], 'Step 1: write a message of up to 500 characters.'],
    'notify at length' => [fn () => [['type' => 'notify', 'user_ids' => [test()->member->id], 'message' => str_repeat('a', 501)]], [], 'Step 1: write a message of up to 500 characters.'],
    'step trigger without a step' => [fn () => [['type' => 'wait', 'amount' => 1, 'unit' => 'days']], ['trigger' => 'milestone_reached'], 'Choose the step that starts the workflow.'],
    'unknown outcome' => [fn () => [['type' => 'wait', 'amount' => 1, 'unit' => 'days']], ['trigger' => 'outcome_recorded', 'trigger_value' => 'won'], 'Choose a known outcome.'],
    'unknown sentiment' => [fn () => [['type' => 'wait', 'amount' => 1, 'unit' => 'days']], ['trigger' => 'review_received', 'trigger_value' => 'angry'], 'Choose a known sentiment.'],
    'a message about an invoice' => [fn () => [['type' => 'send', 'message_template_id' => test()->template->id]], ['trigger' => 'invoice_overdue'], 'Step 1: a workflow for invoices can only wait and notify the team.'],
    'a condition about a review' => [fn () => [['type' => 'condition', 'rules' => ['open_only' => true], 'then' => 'next', 'else' => 'stop']], ['trigger' => 'review_received'], 'Step 1: a workflow for reviews can only wait and notify the team.'],
    'lead rules for content' => [fn () => [['type' => 'wait', 'amount' => 1, 'unit' => 'days']], ['trigger' => 'content_approved', 'exit_rules' => ['open_only' => true]], 'Rules about leads apply only to workflows started by a lead.'],
    'notify someone who cannot see invoices' => [fn () => [['type' => 'notify', 'user_ids' => [User::factory()->role(UserRole::Operations)->create()->id], 'message' => 'Chase it']], ['trigger' => 'invoice_overdue'], 'Step 1: choose team members who can see this client\'s invoices.'],
]);

it('keeps a value only for the sentiment of a review', function (string $trigger, ?string $value, ?string $kept) {
    expect(workflowDefinition([['type' => 'notify', 'user_ids' => [$this->member->id], 'message' => 'Look']], ['trigger' => $trigger, 'trigger_value' => $value]))
        ->trigger_value->toBe($kept);
})->with([
    'negative reviews' => ['review_received', 'negative', 'negative'],
    'any review' => ['review_received', null, null],
    'content' => ['content_approved', 'negative', null],
    'requests' => ['request_overdue', 'qualified', null],
    'invoices' => ['invoice_overdue', 'qualified', null],
]);

it('refuses a trigger about work the plan does not include', function () {
    $this->organization->update(['plan' => Plan::Business]);

    expect(fn () => workflowDefinition([['type' => 'wait', 'amount' => 1, 'unit' => 'days']], ['trigger' => 'invoice_overdue']))
        ->toThrow(ValidationException::class, 'Your plan does not include invoices, payments and finance.');
});

it('notifies only team members who can see the client\'s leads', function () {
    $restricted = User::factory()->role(UserRole::AccountManager, $this->organization, WorkspaceAccess::Selected)->create();
    $restricted->memberships()->sole()->workspaces()->sync([Workspace::factory()->create()->id]);
    $noLeads = User::factory()->role(UserRole::Employee)->create();
    $inactive = User::factory()->role(UserRole::AccountManager)->create();
    $inactive->memberships()->update(['is_active' => false]);

    expect(WorkflowDefinition::notifiableMembers($this->workspace->id)->modelKeys())->toContain($this->member->id)
        ->not->toContain($restricted->id)
        ->not->toContain($noLeads->id)
        ->not->toContain($inactive->id);

    expect(fn () => workflowDefinition([['type' => 'notify', 'user_ids' => [$restricted->id], 'message' => 'Hi']]))
        ->toThrow(ValidationException::class, 'choose team members');
});

it('describes each step in words', function () {
    expect(collect([
        ['type' => 'wait', 'amount' => 1, 'unit' => 'days'],
        ['type' => 'wait', 'amount' => 30, 'unit' => 'minutes'],
        ['type' => 'send', 'message_template_id' => $this->template->id],
        ['type' => 'condition', 'rules' => ['min_milestone' => 'qualified'], 'then' => 4, 'else' => 'stop'],
        ['type' => 'notify', 'user_ids' => [$this->member->id], 'message' => 'Call them'],
    ])->map(WorkflowDefinition::describe(...))->all())->toBe([
        'Wait 1 day',
        'Wait 30 minutes',
        'Send "Welcome"',
        'If reached at least: Qualified: go to step 4; otherwise end',
        'Notify Asha Rao: "Call them"',
    ]);
});

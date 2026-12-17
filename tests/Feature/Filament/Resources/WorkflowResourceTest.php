<?php

use App\Enums\InvoiceStatus;
use App\Enums\Plan;
use App\Enums\UserRole;
use App\Enums\WorkflowRunStatus;
use App\Enums\WorkflowStatus;
use App\Enums\WorkflowTrigger;
use App\Enums\WorkspaceAccess;
use App\Filament\Resources\Workflows\Pages\CreateWorkflow;
use App\Filament\Resources\Workflows\Pages\EditWorkflow;
use App\Filament\Resources\Workflows\Pages\ViewWorkflow;
use App\Filament\Resources\Workflows\RelationManagers\RunsRelationManager;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\Membership;
use App\Models\MessageTemplate;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowRun;
use App\Models\Workspace;
use App\Services\Platform\WorkspaceManager;
use App\Support\Tenancy\TenantContext;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Select;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->manager = User::factory()->role(UserRole::AccountManager)->create(['name' => 'Asha Rao']);
    $this->workspace = app(WorkspaceManager::class)->defaultFor($this->organization->id);
    $this->template = MessageTemplate::factory()->create(['name' => 'Welcome']);
    $this->undoBuilderFake = Builder::fake();
});

afterEach(function () {
    ($this->undoBuilderFake)();
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function workflowForm(array $overrides = []): array
{
    return [
        'workspace_id' => test()->workspace->id,
        'name' => 'Qualified follow-up',
        'trigger' => WorkflowTrigger::MilestoneReached->value,
        'trigger_value' => 'qualified',
        'entry_rules' => ['min_quality_score' => 40],
        'steps' => [
            ['type' => 'send', 'data' => ['message_template_id' => test()->template->id]],
            ['type' => 'wait', 'data' => ['amount' => 2, 'unit' => 'days']],
            ['type' => 'condition', 'data' => ['rules' => ['open_only' => true], 'then' => 'jump', 'then_step' => 5, 'else' => 'stop']],
            ['type' => 'wait', 'data' => ['amount' => 1, 'unit' => 'hours']],
            ['type' => 'notify', 'data' => ['user_ids' => [test()->manager->id], 'message' => 'Call them']],
        ],
        ...$overrides,
    ];
}

it('builds a draft workflow from steps', function () {
    Livewire::actingAs($this->manager)
        ->test(CreateWorkflow::class)
        ->fillForm(workflowForm())
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertRedirect();

    expect(Workflow::query()->sole())
        ->status->toBe(WorkflowStatus::Draft)
        ->trigger->toBe(WorkflowTrigger::MilestoneReached)
        ->trigger_value->toBe('qualified')
        ->entry_rules->toBe(['min_quality_score' => 40])
        ->exit_rules->toBe([])
        ->created_by_user_id->toBe($this->manager->id)
        ->steps->toBe([
            ['type' => 'send', 'message_template_id' => $this->template->id],
            ['type' => 'wait', 'amount' => 2, 'unit' => 'days'],
            ['type' => 'condition', 'rules' => ['open_only' => true], 'then' => 5, 'else' => 'stop'],
            ['type' => 'wait', 'amount' => 1, 'unit' => 'hours'],
            ['type' => 'notify', 'user_ids' => [$this->manager->id], 'message' => 'Call them'],
        ]);
});

it('refuses a definition that cannot run', function () {
    $form = workflowForm();
    $form['steps'][2]['data']['then_step'] = 2;

    Livewire::actingAs($this->manager)
        ->test(CreateWorkflow::class)
        ->fillForm($form)
        ->call('create')
        ->assertNotified('Not saved');

    expect(Workflow::query()->count())->toBe(0);
});

it('edits a draft with its steps as they were saved', function () {
    Livewire::actingAs($this->manager)->test(CreateWorkflow::class)->fillForm(workflowForm())->call('create');
    $workflow = Workflow::query()->sole();

    Livewire::actingAs($this->manager)
        ->test(EditWorkflow::class, ['record' => $workflow->getRouteKey()])
        ->assertSchemaStateSet(fn (array $state) => expect($state['steps'][2]['type'])->toBe('condition')
            ->and($state['steps'][2]['data'])->toMatchArray(['then' => 'jump', 'then_step' => 5, 'else' => 'stop'])
            ->and($state['steps'][2]['data']['rules']['open_only'])->toBeTrue())
        ->fillForm(['name' => 'Renamed'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($workflow->fresh())->name->toBe('Renamed')->steps->toBe(Workflow::query()->sole()->steps)
        ->and($workflow->fresh()->steps[2]['then'])->toBe(5);
});

it('keeps workflow names unique for a client', function () {
    Workflow::factory()->create(['name' => 'Qualified follow-up', 'workspace_id' => $this->workspace->id]);
    $draft = Workflow::factory()->create(['name' => 'Second', 'workspace_id' => $this->workspace->id]);

    Livewire::actingAs($this->manager)
        ->test(CreateWorkflow::class)
        ->fillForm(workflowForm())
        ->call('create')
        ->assertHasFormErrors(['name']);

    Livewire::actingAs($this->manager)
        ->test(EditWorkflow::class, ['record' => $draft->getRouteKey()])
        ->fillForm(['description' => 'Still called Second'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(Workflow::query()->count())->toBe(2)
        ->and($draft->fresh()->description)->toBe('Still called Second');
});

it('deletes only a draft that never ran', function () {
    $draft = Workflow::factory()->create();
    $ran = Workflow::factory()->create();
    WorkflowRun::query()->create(['workspace_id' => $ran->workspace_id, 'workflow_id' => $ran->id, 'lead_id' => Lead::factory()->create()->id, 'status' => WorkflowRunStatus::Stopped, 'step' => 0, 'started_at' => now()]);

    expect($this->manager->can('delete', $draft))->toBeTrue()
        ->and($this->manager->can('delete', $ran))->toBeFalse()
        ->and($this->manager->can('delete', Workflow::factory()->active()->create()))->toBeFalse();
});

it('switches a workflow on, pauses, resumes and archives it', function () {
    $workflow = Workflow::factory()->create(['steps' => [['type' => 'send', 'message_template_id' => $this->template->id]]]);
    $page = fn () => Livewire::actingAs($this->manager)->test(ViewWorkflow::class, ['record' => $workflow->getRouteKey()]);

    $page()->assertActionHidden('pause')->callAction('activate')->assertNotified('Workflow switched on');
    expect($workflow->fresh()->status)->toBe(WorkflowStatus::Active);

    $page()->assertActionHidden('edit')->callAction('pause')->assertNotified('Workflow paused');
    expect($workflow->fresh()->status)->toBe(WorkflowStatus::Paused);

    $page()->assertActionHidden('edit')->callAction('activate')->assertNotified('Workflow switched on');
    $page()->callAction('archive')->assertNotified('Workflow archived');

    expect($workflow->fresh()->status)->toBe(WorkflowStatus::Archived);
    $page()->assertActionHidden('activate')->assertActionHidden('pause')->assertActionHidden('archive');
    $this->actingAs($this->manager)->get(route('filament.admin.resources.workflows.edit', ['record' => $workflow]))->assertForbidden();
});

it('explains why a workflow cannot be switched on', function () {
    $workflow = Workflow::factory()->create(['steps' => [['type' => 'send', 'message_template_id' => MessageTemplate::factory()->create(['is_active' => false])->id]]]);

    Livewire::actingAs($this->manager)
        ->test(ViewWorkflow::class, ['record' => $workflow->getRouteKey()])
        ->assertSee('Cannot be switched on yet: Step 1: the template is switched off.')
        ->callAction('activate')
        ->assertNotified('Not saved');

    expect($workflow->fresh()->status)->toBe(WorkflowStatus::Draft);
});

it('duplicates a workflow as a draft to change it', function () {
    $workflow = Workflow::factory()->active()->create(['name' => 'Nurture']);

    Livewire::actingAs($this->manager)
        ->test(ViewWorkflow::class, ['record' => $workflow->getRouteKey()])
        ->callAction('replicate');

    expect(Workflow::query()->where('name', 'Copy of Nurture')->sole())
        ->status->toBe(WorkflowStatus::Draft)
        ->activated_at->toBeNull()
        ->steps->toBe($workflow->steps)
        ->created_by_user_id->toBe($this->manager->id);
});

it('lists the leads in a workflow with what happened to each', function () {
    $workflow = Workflow::factory()->active()->create();
    $lead = Lead::factory()->create(['reference' => 'FH-26-000321']);
    $run = WorkflowRun::query()->create(['workspace_id' => $workflow->workspace_id, 'workflow_id' => $workflow->id, 'lead_id' => $lead->id, 'status' => WorkflowRunStatus::Active, 'step' => 0, 'next_run_at' => now()->addDay(), 'started_at' => now(), 'history' => [['step' => null, 'at' => now()->toIso8601String(), 'note' => 'Started: a new lead arrives'], ['step' => 1, 'at' => now()->toIso8601String(), 'note' => 'Waiting until tomorrow.']]]);

    Livewire::actingAs($this->manager)
        ->test(RunsRelationManager::class, ['ownerRecord' => $workflow, 'pageClass' => ViewWorkflow::class])
        ->assertSee(['FH-26-000321', $lead->customer_name, 'In progress', '1 of 1'])
        ->mountAction(TestAction::make('history')->table($run))
        ->assertMountedActionModalSee(['Started: a new lead arrives', 'Step 1: Waiting until tomorrow.']);
});

it('lets analysts see workflows but not change or run them', function () {
    $analyst = User::factory()->role(UserRole::Analyst)->create();
    $workflow = Workflow::factory()->create();

    Livewire::actingAs($analyst)
        ->test(ViewWorkflow::class, ['record' => $workflow->getRouteKey()])
        ->assertActionHidden('activate')
        ->assertActionHidden('replicate')
        ->assertActionHidden('edit');

    $this->actingAs($analyst)->get(route('filament.admin.resources.workflows.create'))->assertForbidden();
});

it('shows a member limited to some clients only their workflows', function () {
    $other = Workspace::factory()->create();
    $theirs = Workflow::factory()->create(['workspace_id' => $other->id]);
    $member = User::factory()->role(UserRole::AccountManager, $this->organization, WorkspaceAccess::Selected)->create();
    Membership::query()->where('user_id', $member->id)->sole()->workspaces()->sync([$this->workspace->id]);
    $this->actingAs($member);
    TenantContext::restrictToWorkspaces([$this->workspace->id]);

    $this->get(route('filament.admin.resources.workflows.view', ['record' => $theirs]))->assertNotFound();
});

it('is closed to organizations whose plan has no marketing automation', function () {
    $this->organization->update(['plan' => Plan::Trial]);

    $this->actingAs(User::factory()->role(UserRole::Owner)->create())->get(route('filament.admin.resources.workflows.index'))->assertForbidden();
});

it('builds a workflow about overdue invoices that waits and notifies the team', function () {
    Livewire::actingAs($this->manager)
        ->test(CreateWorkflow::class)
        ->fillForm([
            'workspace_id' => $this->workspace->id,
            'name' => 'Chase payment',
            'trigger' => WorkflowTrigger::InvoiceOverdue->value,
            'steps' => [
                ['type' => 'notify', 'data' => ['user_ids' => [$this->manager->id], 'message' => 'Call the client']],
                ['type' => 'wait', 'data' => ['amount' => 3, 'unit' => 'days']],
            ],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Workflow::query()->sole())
        ->trigger->toBe(WorkflowTrigger::InvoiceOverdue)
        ->trigger_value->toBeNull()
        ->entry_rules->toBe([])
        ->steps->toBe([
            ['type' => 'notify', 'user_ids' => [$this->manager->id], 'message' => 'Call the client'],
            ['type' => 'wait', 'amount' => 3, 'unit' => 'days'],
        ]);
});

it('offers only the triggers the plan includes', function () {
    $this->organization->update(['plan' => Plan::Business]);

    Livewire::actingAs($this->manager)
        ->test(CreateWorkflow::class)
        ->assertFormFieldExists('trigger', fn (Select $field): bool => array_key_exists(WorkflowTrigger::ReviewReceived->value, $field->getOptions())
            && array_key_exists(WorkflowTrigger::RequestOverdue->value, $field->getOptions())
            && ! array_key_exists(WorkflowTrigger::InvoiceOverdue->value, $field->getOptions()));
});

it('lists the invoices in a workflow, named only to members who may see invoices', function () {
    $workflow = Workflow::factory()->active()->create(['trigger' => WorkflowTrigger::InvoiceOverdue, 'steps' => [['type' => 'notify', 'user_ids' => [$this->manager->id], 'message' => 'Call the client']]]);
    $invoice = Invoice::factory()->create();
    $invoice->forceFill(['status' => InvoiceStatus::Issued, 'number' => 'INV-7', 'due_date' => '2026-12-14'])->save();
    WorkflowRun::query()->create(['workspace_id' => $workflow->workspace_id, 'workflow_id' => $workflow->id, 'subject_type' => $invoice->getMorphClass(), 'subject_id' => $invoice->id, 'status' => WorkflowRunStatus::Completed, 'step' => 1, 'started_at' => now(), 'end_reason' => 'All steps done.']);

    Livewire::actingAs($this->manager)
        ->test(ViewWorkflow::class, ['record' => $workflow->getRouteKey()])
        ->assertSee(['An invoice passes its due date', 'The invoice is paid or voided']);
    Livewire::actingAs($this->manager)
        ->test(RunsRelationManager::class, ['ownerRecord' => $workflow, 'pageClass' => ViewWorkflow::class])
        ->assertSee('Invoice INV-7, due 14 Dec 2026');
    Livewire::actingAs(User::factory()->role(UserRole::Operations)->create())
        ->test(RunsRelationManager::class, ['ownerRecord' => $workflow, 'pageClass' => ViewWorkflow::class])
        ->assertSee('Invoice #'.$invoice->id)
        ->assertDontSee('INV-7');
});

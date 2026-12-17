<?php

use App\Enums\ContentStage;
use App\Enums\InvoiceStatus;
use App\Enums\Plan;
use App\Enums\ReputationStatus;
use App\Enums\RequestStatus;
use App\Enums\ReviewDecision;
use App\Enums\UserRole;
use App\Enums\WorkflowRunStatus;
use App\Enums\WorkflowTrigger;
use App\Models\ClientRequest;
use App\Models\ContentItem;
use App\Models\Invoice;
use App\Models\ReputationSource;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowRun;
use App\Services\Content\ContentWorkflow;
use App\Services\Marketing\Workflows\WorkflowEngine;
use App\Services\Reputation\Reputation;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Mail::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-15 11:00', 'Asia/Kolkata'));
    $this->manager = User::factory()->role(UserRole::AccountManager)->create(['name' => 'Asha Rao']);
});

/**
 * An active workflow that notifies the manager, waits a day and notifies again.
 *
 * @param  array<string, mixed>  $attributes
 */
function reminderWorkflow(WorkflowTrigger $trigger, string $name, array $attributes = []): Workflow
{
    return Workflow::factory()->active()->create([
        'name' => $name,
        'trigger' => $trigger,
        'steps' => [
            ['type' => 'notify', 'user_ids' => [test()->manager->id], 'message' => 'Look at it today'],
            ['type' => 'wait', 'amount' => 1, 'unit' => 'days'],
            ['type' => 'notify', 'user_ids' => [test()->manager->id], 'message' => 'Still waiting'],
        ],
        ...$attributes,
    ]);
}

function subjectRun(Workflow $workflow, Model $subject): WorkflowRun
{
    return WorkflowRun::query()->where('workflow_id', $workflow->id)->where('subject_type', $subject->getMorphClass())->where('subject_id', $subject->getKey())->sole();
}

/**
 * @return Collection<int, DatabaseNotification>
 */
function workflowNotifications(string $workflowName): Collection
{
    return DatabaseNotification::query()->orderBy('created_at')->get()->filter(fn (DatabaseNotification $notification): bool => str_starts_with((string) ($notification->data['title'] ?? ''), $workflowName.': '))->values();
}

function issuedInvoice(string $number, string $dueDate): Invoice
{
    $invoice = Invoice::factory()->create();
    $invoice->forceFill(['status' => InvoiceStatus::Issued, 'number' => $number, 'issue_date' => '2026-11-30', 'due_date' => $dueDate, 'total' => 1000, 'issued_at' => now()])->save();

    return $invoice;
}

it('starts a workflow when content is approved, with a link to it, and ends it once archived', function () {
    $workflow = reminderWorkflow(WorkflowTrigger::ContentApproved, 'Schedule it');
    $item = ContentItem::factory()->stage(ContentStage::InternalReview)->create(['title' => 'Diwali reel', 'requires_client_approval' => false]);

    app(ContentWorkflow::class)->reviewInternally($item, $this->manager, ReviewDecision::Approved);

    $notification = workflowNotifications('Schedule it')->sole();
    expect($notification->notifiable_id)->toBe($this->manager->id)
        ->and($notification->data['title'])->toBe('Schedule it: "Diwali reel"')
        ->and($notification->data['body'])->toBe('Look at it today')
        ->and($notification->data['actions'][0]['label'])->toBe('Open the content')
        ->and($notification->data['actions'][0]['url'])->toEndWith('/content-items/'.$item->getRouteKey())
        ->and(subjectRun($workflow, $item))->status->toBe(WorkflowRunStatus::Active)->lead_id->toBeNull();

    app(ContentWorkflow::class)->archive($item->fresh(), $this->manager);
    $this->travel(1)->days();
    $this->travel(1)->minutes();
    app(WorkflowEngine::class)->advance(subjectRun($workflow, $item));

    expect(subjectRun($workflow, $item))->status->toBe(WorkflowRunStatus::Exited)->end_reason->toBe('The content was archived.')
        ->and(workflowNotifications('Schedule it'))->toHaveCount(1);
});

it('starts nothing when changes are asked for', function () {
    reminderWorkflow(WorkflowTrigger::ContentApproved, 'Schedule it');
    $item = ContentItem::factory()->stage(ContentStage::InternalReview)->create(['requires_client_approval' => false]);

    app(ContentWorkflow::class)->reviewInternally($item, $this->manager, ReviewDecision::ChangesRequested, 'Recut the video');

    expect(WorkflowRun::query()->count())->toBe(0);
});

it('starts a workflow when a review arrives, for the sentiment it waits for, until it is answered', function () {
    $unhappy = reminderWorkflow(WorkflowTrigger::ReviewReceived, 'Unhappy', ['trigger_value' => 'negative']);
    $every = reminderWorkflow(WorkflowTrigger::ReviewReceived, 'Every review');
    $reputation = app(Reputation::class);
    $source = ReputationSource::factory()->create();

    $complaint = $reputation->record($source, ['rating' => 2, 'body' => 'Nobody called back', 'author_name' => 'Ravi K']);
    $praise = $reputation->record($source, ['rating' => 5, 'body' => 'Quick and kind']);
    $reputation->record($source, ['kind' => 'mention', 'body' => 'Worst service, never again']);

    expect(WorkflowRun::query()->where('workflow_id', $unhappy->id)->pluck('subject_id')->all())->toBe([$complaint->id])
        ->and(WorkflowRun::query()->where('workflow_id', $every->id)->orderBy('subject_id')->pluck('subject_id')->all())->toBe([$complaint->id, $praise->id])
        ->and(workflowNotifications('Unhappy')->sole()->data['title'])->toBe('Unhappy: Review by Ravi K (2 of 5)');

    $complaint->forceFill(['status' => ReputationStatus::Responded])->save();
    $this->travel(1)->days();
    $this->travel(1)->minutes();
    app(WorkflowEngine::class)->advance(subjectRun($unhappy, $complaint));
    app(WorkflowEngine::class)->advance(subjectRun($every, $praise));

    expect(subjectRun($unhappy, $complaint))->status->toBe(WorkflowRunStatus::Exited)->end_reason->toBe('The review was answered.')
        ->and(subjectRun($every, $praise))->status->toBe(WorkflowRunStatus::Completed)
        ->and(workflowNotifications('Every review')->pluck('data.body')->all())->toBe(['Look at it today', 'Look at it today', 'Still waiting']);
});

it('starts a workflow for requests that pass their due date after it is switched on, once each', function () {
    $workflow = reminderWorkflow(WorkflowTrigger::RequestOverdue, 'Late requests');
    ClientRequest::factory()->create(['subject' => 'Already late', 'due_at' => now()->subHour()]);
    $banner = ClientRequest::factory()->create(['subject' => 'New banner', 'due_at' => now()->addHour()]);
    ClientRequest::factory()->create(['subject' => 'Done in time', 'due_at' => now()->addHour(), 'status' => RequestStatus::Resolved, 'resolved_at' => now()]);

    $this->artisan('fynnhub:workflows-run')->assertSuccessful();
    expect(WorkflowRun::query()->count())->toBe(0);

    $this->travel(2)->hours();
    $this->artisan('fynnhub:workflows-run')->assertSuccessful();
    $this->artisan('fynnhub:workflows-run')->assertSuccessful();

    expect(subjectRun($workflow, $banner))->status->toBe(WorkflowRunStatus::Active)
        ->and(WorkflowRun::query()->count())->toBe(1)
        ->and(workflowNotifications('Late requests')->sole()->data['title'])->toBe('Late requests: '.$banner->reference().': New banner');

    $banner->forceFill(['status' => RequestStatus::Resolved, 'resolved_at' => now()])->save();
    $this->travel(1)->days();
    $this->artisan('fynnhub:workflows-run')->assertSuccessful();

    expect(subjectRun($workflow, $banner))->status->toBe(WorkflowRunStatus::Exited)->end_reason->toBe('The request was resolved.');
});

it('starts a workflow for invoices from the day they are overdue, and stops it once paid', function () {
    $workflow = reminderWorkflow(WorkflowTrigger::InvoiceOverdue, 'Chase payment');
    issuedInvoice('INV-1', '2026-12-13');
    $dueYesterday = issuedInvoice('INV-2', '2026-12-14');
    $dueTomorrow = issuedInvoice('INV-3', '2026-12-16');
    Invoice::factory()->create(['due_date' => '2026-12-14']);

    $this->artisan('fynnhub:workflows-run')->assertSuccessful();

    expect(WorkflowRun::query()->pluck('subject_id')->all())->toBe([$dueYesterday->id])
        ->and(workflowNotifications('Chase payment')->sole()->data['title'])->toBe('Chase payment: Invoice INV-2, due 14 Dec 2026');

    $dueYesterday->forceFill(['status' => InvoiceStatus::Paid, 'amount_paid' => 1000])->save();
    $this->travelTo(CarbonImmutable::parse('2026-12-17 00:30', 'Asia/Kolkata'));
    $this->artisan('fynnhub:workflows-run')->assertSuccessful();

    expect(subjectRun($workflow, $dueYesterday))->status->toBe(WorkflowRunStatus::Exited)->end_reason->toBe('The invoice was paid.')
        ->and(subjectRun($workflow, $dueTomorrow))->status->toBe(WorkflowRunStatus::Active);
});

it('notifies only members who may still see the work', function () {
    $workflow = reminderWorkflow(WorkflowTrigger::InvoiceOverdue, 'Chase payment');
    $this->manager->memberships()->sole()->update(['role' => UserRole::Operations]);

    app(WorkflowEngine::class)->enroll(issuedInvoice('INV-9', '2026-12-14'), WorkflowTrigger::InvoiceOverdue);

    expect(DatabaseNotification::query()->count())->toBe(0)
        ->and(WorkflowRun::query()->sole()->history[1]['note'])->toBe('Nobody to notify: the chosen members can no longer see this invoice.');
});

it('starts nothing and stops runs for work the plan no longer includes', function () {
    $workflow = reminderWorkflow(WorkflowTrigger::InvoiceOverdue, 'Chase payment');
    [$run] = app(WorkflowEngine::class)->enroll(issuedInvoice('INV-4', '2026-12-14'), WorkflowTrigger::InvoiceOverdue);

    $this->organization->update(['plan' => Plan::Business]);
    issuedInvoice('INV-5', '2026-12-15');
    $this->travel(2)->days();
    $this->artisan('fynnhub:workflows-run')->assertSuccessful();

    expect(WorkflowRun::query()->count())->toBe(1)
        ->and($run->fresh())->status->toBe(WorkflowRunStatus::Stopped)->end_reason->toBe('The plan no longer includes invoices, payments and finance.')
        ->and(workflowNotifications('Chase payment'))->toHaveCount(1);
});

it('starts a workflow once for the same work, and only for its own kind', function () {
    $workflow = reminderWorkflow(WorkflowTrigger::InvoiceOverdue, 'Chase payment');
    $invoice = issuedInvoice('INV-6', '2026-12-14');
    $engine = app(WorkflowEngine::class);

    expect($engine->enroll($invoice, WorkflowTrigger::InvoiceOverdue))->toHaveCount(1)
        ->and($engine->enroll($invoice, WorkflowTrigger::InvoiceOverdue))->toBe([])
        ->and($engine->enroll(ClientRequest::factory()->create(), WorkflowTrigger::InvoiceOverdue))->toBe([])
        ->and(subjectRun($workflow, $invoice)->history[0]['note'])->toBe('Started: an invoice passes its due date');
});

<?php

use App\Enums\DeliverableStatus;
use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Models\Deliverable;
use App\Models\Membership;
use App\Models\ServiceAgreement;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\DeliverableNotification;
use App\Services\Delivery\DeliveryTracker;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    $this->manager = User::factory()->role(UserRole::AccountManager)->create();
    $this->designer = User::factory()->role(UserRole::Operations)->create();
    $this->workspace = Workspace::factory()->create(['account_manager_user_id' => $this->manager->id]);
    $this->client = User::factory()->role(UserRole::Client, $this->organization, WorkspaceAccess::Selected)->create();
    Membership::query()->where('user_id', $this->client->id)->sole()->workspaces()->sync([$this->workspace->id]);
    $this->agreement = ServiceAgreement::factory()->create(['workspace_id' => $this->workspace->id, 'revision_limit' => 1]);
    $this->deliverable = Deliverable::factory()->create(['workspace_id' => $this->workspace->id, 'service_agreement_id' => $this->agreement->id]);
    $this->tracker = app(DeliveryTracker::class);
});

it('takes work from assignment to publication and tells the right people', function () {
    $this->tracker->assign($this->deliverable, $this->designer, $this->manager);
    expect($this->deliverable->fresh()->status)->toBe(DeliverableStatus::Assigned);
    Notification::assertSentTo($this->designer, DeliverableNotification::class);

    $this->tracker->start($this->deliverable, $this->designer);
    $this->tracker->complete($this->deliverable, $this->designer);
    Notification::assertSentTo($this->client, DeliverableNotification::class);

    $this->tracker->approve($this->deliverable, $this->client);
    Notification::assertSentTo($this->manager, DeliverableNotification::class);

    $this->tracker->publish($this->deliverable, $this->manager, 'https://example.test/post/1');

    expect($this->deliverable->fresh())
        ->status->toBe(DeliverableStatus::Published)
        ->approved_by_user_id->toBe($this->client->id)
        ->published_url->toBe('https://example.test/post/1');
});

it('counts revisions and reports the one beyond the agreement limit', function () {
    $this->deliverable->update(['status' => DeliverableStatus::Completed, 'assigned_to_user_id' => $this->designer->id]);

    expect($this->tracker->requestRevision($this->deliverable, $this->client, 'Bigger logo'))->toBeFalse();
    Notification::assertSentTo($this->designer, DeliverableNotification::class);

    $this->tracker->complete($this->deliverable, $this->designer);

    expect($this->tracker->requestRevision($this->deliverable, $this->client, 'Different colour'))->toBeTrue()
        ->and($this->deliverable->fresh())
        ->status->toBe(DeliverableStatus::InProgress)
        ->revision_count->toBe(2)
        ->last_feedback->toBe('Different colour');
});

it('makes revised work due again within the agreed turnaround, in working days', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-17 10:00', 'Asia/Kolkata'));
    $this->agreement->update(['turnaround_days' => 3]);
    $this->deliverable->update(['status' => DeliverableStatus::Completed, 'due_on' => '2026-12-31']);
    $withoutTurnaround = Deliverable::factory()->create([
        'workspace_id' => $this->workspace->id,
        'service_agreement_id' => ServiceAgreement::factory()->create(['workspace_id' => $this->workspace->id, 'turnaround_days' => null])->id,
        'status' => DeliverableStatus::Completed,
        'due_on' => '2026-12-31',
    ]);

    $this->tracker->requestRevision($this->deliverable->fresh(), $this->client, 'Bigger logo');
    $this->tracker->requestRevision($withoutTurnaround, $this->client, 'Bigger logo');

    expect($this->deliverable->fresh()->due_on->toDateString())->toBe('2026-12-22')
        ->and($withoutTurnaround->fresh()->due_on->toDateString())->toBe('2026-12-31');
});

it('counts the turnaround of revised work in the organization\'s own working days', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-18 10:00', 'Asia/Kolkata'));
    $this->organization->update(['settings' => ['working_hours' => ['days' => [1, 2, 3, 4, 5, 6], 'from' => '09:30', 'to' => '18:30']]]);
    $this->agreement->update(['turnaround_days' => 2]);
    $this->deliverable->update(['status' => DeliverableStatus::Completed, 'due_on' => '2026-12-31']);

    $this->tracker->requestRevision($this->deliverable->fresh(), $this->client, 'Bigger logo');

    expect($this->deliverable->fresh()->due_on->toDateString())->toBe('2026-12-21');
});

it('refuses a move the workflow does not allow', function (DeliverableStatus $from, Closure $move) {
    $this->deliverable->update(['status' => $from]);

    expect(fn () => $move($this->tracker, $this->deliverable, $this->manager))->toThrow(ValidationException::class)
        ->and($this->deliverable->fresh()->status)->toBe($from);
})->with([
    'approve planned work' => [DeliverableStatus::Planned, fn ($tracker, $deliverable, $user) => $tracker->approve($deliverable, $user)],
    'publish unapproved work' => [DeliverableStatus::Completed, fn ($tracker, $deliverable, $user) => $tracker->publish($deliverable, $user)],
    'revise work in progress' => [DeliverableStatus::InProgress, fn ($tracker, $deliverable, $user) => $tracker->requestRevision($deliverable, $user, 'x')],
    'cancel published work' => [DeliverableStatus::Published, fn ($tracker, $deliverable, $user) => $tracker->cancel($deliverable, $user, 'x')],
]);

it('only assigns work to the delivery team', function () {
    expect(fn () => $this->tracker->assign($this->deliverable, $this->client, $this->manager))->toThrow(ValidationException::class)
        ->and($this->deliverable->fresh()->assigned_to_user_id)->toBeNull();
});

it('restores cancelled work to its assignee', function () {
    $this->tracker->assign($this->deliverable, $this->designer, $this->manager);
    $this->tracker->cancel($this->deliverable, $this->manager, 'Client paused the campaign');

    expect($this->deliverable->fresh())->status->toBe(DeliverableStatus::Cancelled)->cancel_reason->toBe('Client paused the campaign');

    $this->tracker->restore($this->deliverable, $this->manager);

    expect($this->deliverable->fresh())->status->toBe(DeliverableStatus::Assigned)->cancelled_at->toBeNull();
});

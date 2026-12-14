<?php

use App\Enums\AlertStatus;
use App\Enums\RequestPriority;
use App\Enums\RequestStatus;
use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Models\Alert;
use App\Models\ClientRequest;
use App\Models\Membership;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\ClientRequestNotification;
use App\Services\Clients\ClientRequestDesk;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    $this->manager = User::factory()->role(UserRole::AccountManager)->create();
    $this->workspace = Workspace::factory()->create(['account_manager_user_id' => $this->manager->id]);
    $this->client = User::factory()->role(UserRole::Client, $this->organization, WorkspaceAccess::Selected)->create();
    Membership::query()->where('user_id', $this->client->id)->sole()->workspaces()->sync([$this->workspace->id]);
    $this->desk = app(ClientRequestDesk::class);
});

/**
 * Raise a request as the client user, inside their workspace.
 */
function raisedByClient(array $data = []): ClientRequest
{
    TenantContext::restrictToWorkspaces([test()->workspace->id]);

    $request = test()->desk->raise(test()->workspace, [
        'category' => 'change_request',
        'subject' => 'Change the banner',
        'description' => 'Use the new offer.',
        ...$data,
    ], test()->client);

    TenantContext::restrictToWorkspaces(null);

    return $request;
}

it('sets the due time from the priority, assigns the account manager and tells them', function () {
    $this->freezeTime();

    $request = raisedByClient(['priority' => 'high']);

    expect($request)
        ->status->toBe(RequestStatus::Open)
        ->priority->toBe(RequestPriority::High)
        ->due_at->toDateTimeString()->toBe(now()->addHours(24)->toDateTimeString())
        ->assigned_to_user_id->toBe($this->manager->id);

    Notification::assertSentTo($this->manager, ClientRequestNotification::class);
    Notification::assertNotSentTo($this->client, ClientRequestNotification::class);
});

it('keeps internal notes from the client and records the first response on a public reply', function () {
    $request = raisedByClient();

    $this->desk->comment($request, $this->manager, 'Checking with design', internal: true);
    Notification::assertNotSentTo($this->client, ClientRequestNotification::class);
    expect($request->fresh()->first_response_at)->toBeNull();

    $this->desk->comment($request, $this->manager, 'Done, please check');
    Notification::assertSentTo($this->client, ClientRequestNotification::class);
    expect($request->fresh()->first_response_at)->not->toBeNull();
});

it('never lets a client user write an internal note', function () {
    $request = raisedByClient();

    $comment = $this->desk->comment($request, $this->client, 'Any update?', internal: true);

    expect($comment->is_internal)->toBeFalse();
    Notification::assertSentTo($this->manager, ClientRequestNotification::class);
});

it('reopens a request when the client answers while the agency waits on them', function () {
    $request = raisedByClient();
    $this->desk->changeStatus($request, RequestStatus::WaitingOnClient, $this->manager, 'Which banner size?');

    $this->desk->comment($request->fresh(), $this->client, '1200 x 628');

    expect($request->fresh()->status)->toBe(RequestStatus::Open);
});

it('alerts the agency on escalation, makes the request urgent and clears the alert once resolved', function () {
    $request = raisedByClient(['priority' => 'low']);

    $this->desk->escalate($request, $this->client, 'Campaign goes live tomorrow');

    $alert = Alert::query()->where('key', ClientRequestDesk::escalationAlertKey($request))->sole();
    expect($request->fresh())
        ->priority->toBe(RequestPriority::Urgent)
        ->escalated_at->not->toBeNull()
        ->due_at->lte(now()->addHours(RequestPriority::Urgent->targetHours()))->toBeTrue()
        ->and($alert->status)->toBe(AlertStatus::Open);

    $this->desk->changeStatus($request->fresh(), RequestStatus::Resolved, $this->manager);

    expect($alert->fresh()->status)->toBe(AlertStatus::Resolved)
        ->and($request->fresh()->resolved_at)->not->toBeNull();
});

it('refuses replies to a closed request and assignment to a client user', function () {
    $request = raisedByClient();

    expect(fn () => $this->desk->assign($request, $this->client, $this->manager))->toThrow(ValidationException::class);

    $this->desk->changeStatus($request, RequestStatus::Closed, $this->manager);

    expect(fn () => $this->desk->comment($request->fresh(), $this->client, 'One more thing'))->toThrow(ValidationException::class, 'closed');
});

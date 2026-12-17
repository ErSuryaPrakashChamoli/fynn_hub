<?php

use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Models\AuditLog;
use App\Models\Deliverable;
use App\Models\Membership;
use App\Models\Project;
use App\Models\TimeEntry;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Finance\TimeTracker;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 23:30', 'Asia/Kolkata'));
    $this->tracker = app(TimeTracker::class);
    $this->client = Workspace::factory()->create();
    $this->member = User::factory()->role(UserRole::AccountManager)->create();
    $this->membership = Membership::query()->where('user_id', $this->member->id)->sole();
});

it('logs a member\'s time for a client at the cost rate they have when it is logged', function () {
    $this->membership->update(['hourly_cost' => 600]);
    $deliverable = Deliverable::factory()->create(['workspace_id' => $this->client->id]);

    $entry = $this->tracker->log($this->member, ['workspace_id' => (string) $this->client->id, 'deliverable_id' => $deliverable->id, 'worked_on' => '2026-12-15', 'minutes' => 90, 'description' => ' Shoot planning ']);
    $this->membership->update(['hourly_cost' => 900]);

    expect($entry->fresh())->user_id->toBe($this->member->id)->workspace_id->toBe($this->client->id)->deliverable_id->toBe($deliverable->id)
        ->worked_on->toDateString()->toBe('2026-12-15')->minutes->toBe(90)->description->toBe('Shoot planning')
        ->billable->toBeTrue()->hourly_cost->toBe('600.00')->cost_currency->toBe('INR')
        ->and(AuditLog::query()->where('action', 'time_entry.created')->exists())->toBeTrue();
});

it('keeps the cost rate an entry was logged at when it is changed later', function () {
    $this->membership->update(['hourly_cost' => 600]);
    $entry = $this->tracker->log($this->member, ['workspace_id' => $this->client->id, 'worked_on' => '2026-12-15', 'minutes' => 90]);
    $this->membership->update(['hourly_cost' => 900]);

    expect($this->tracker->log($this->member, ['workspace_id' => $this->client->id, 'worked_on' => '2026-12-15', 'minutes' => 120], $entry)->fresh())
        ->minutes->toBe(120)->hourly_cost->toBe('600.00');
});

it('takes time only from active members of the organization', function () {
    $this->membership->update(['is_active' => false]);

    expect(fn () => $this->tracker->log($this->member, ['worked_on' => '2026-12-15', 'minutes' => 30]))->toThrow(ValidationException::class, 'Only members of the organization log time');
});

it('never bills time for the organization itself, and leaves time uncosted without a rate', function () {
    $entry = $this->tracker->log($this->member, ['workspace_id' => null, 'deliverable_id' => 5, 'worked_on' => '2026-12-14', 'minutes' => 60, 'billable' => true]);

    expect($entry)->workspace_id->toBeNull()->deliverable_id->toBeNull()->billable->toBeFalse()->hourly_cost->toBeNull()->cost_currency->toBeNull();
});

it('refuses time that cannot be right', function (Closure $data, string $message) {
    expect(fn () => $this->tracker->log($this->member, $data($this->client)))->toThrow(ValidationException::class, $message)
        ->and(TimeEntry::query()->count())->toBe(0);
})->with([
    'nothing' => [fn () => ['worked_on' => '2026-12-15', 'minutes' => 0], 'between 1 minute and 24 hours'],
    'more than a day' => [fn () => ['worked_on' => '2026-12-15', 'minutes' => 1441], 'between 1 minute and 24 hours'],
    'tomorrow, in the organization\'s calendar' => [fn () => ['worked_on' => '2026-12-16', 'minutes' => 30], 'a day still to come'],
    'a deliverable of another client' => [fn (Workspace $client) => ['workspace_id' => $client->id, 'deliverable_id' => Deliverable::factory()->create(['workspace_id' => Workspace::factory()->create()->id])->id, 'worked_on' => '2026-12-15', 'minutes' => 30], 'this client\'s deliverables'],
    'a project of another client' => [fn (Workspace $client) => ['workspace_id' => $client->id, 'project_id' => Project::factory()->create(['workspace_id' => Workspace::factory()->create()->id])->id, 'worked_on' => '2026-12-15', 'minutes' => 30], 'this client\'s projects'],
]);

it('keeps a member\'s day within 24 hours, counting the entry being changed only once', function () {
    $morning = $this->tracker->log($this->member, ['worked_on' => '2026-12-15', 'minutes' => 900]);
    $this->tracker->log($this->member, ['worked_on' => '2026-12-14', 'minutes' => 900]);
    $this->tracker->log(User::factory()->role(UserRole::Analyst)->create(), ['worked_on' => '2026-12-15', 'minutes' => 900]);

    expect(fn () => $this->tracker->log($this->member, ['worked_on' => '2026-12-15', 'minutes' => 541]))->toThrow(ValidationException::class, 'more than 24 hours on 15 Dec 2026')
        ->and($this->tracker->log($this->member, ['worked_on' => '2026-12-15', 'minutes' => 540])->minutes)->toBe(540)
        ->and($this->tracker->log($this->member, ['worked_on' => '2026-12-15', 'minutes' => 900], $morning)->minutes)->toBe(900);
});

it('logs time only for clients the member can see', function () {
    $limited = User::factory()->role(UserRole::AccountManager, $this->organization, WorkspaceAccess::Selected)->create();
    Membership::query()->where('user_id', $limited->id)->sole()->workspaces()->sync([$this->client->id]);

    expect($this->tracker->log($limited, ['workspace_id' => $this->client->id, 'worked_on' => '2026-12-15', 'minutes' => 30])->workspace_id)->toBe($this->client->id)
        ->and(fn () => $this->tracker->log($limited, ['workspace_id' => Workspace::factory()->create()->id, 'worked_on' => '2026-12-15', 'minutes' => 30]))
        ->toThrow(ValidationException::class, 'Choose one of your clients');
});

it('gives time logged before a rate was set the member\'s current rate', function () {
    $earlier = $this->tracker->log($this->member, ['workspace_id' => $this->client->id, 'worked_on' => '2026-12-10', 'minutes' => 60]);
    $someoneElse = TimeEntry::factory()->create(['user_id' => User::factory()->role(UserRole::Analyst)->create()->id]);
    $alreadyCosted = TimeEntry::factory()->create(['user_id' => $this->member->id, 'worked_on' => '2026-12-11', 'hourly_cost' => 500, 'cost_currency' => 'INR']);
    $admin = User::factory()->role(UserRole::Admin)->create();

    expect(fn () => $this->tracker->costUncosted($this->membership, $admin))->toThrow(ValidationException::class, 'cost rate first');

    $this->membership->update(['hourly_cost' => 750]);

    expect($this->tracker->costUncosted($this->membership->fresh(), $admin))->toBe(1)
        ->and($earlier->fresh())->hourly_cost->toBe('750.00')->cost_currency->toBe('INR')
        ->and($someoneElse->fresh()->hourly_cost)->toBeNull()
        ->and($alreadyCosted->fresh()->hourly_cost)->toBe('500.00')
        ->and($this->tracker->costUncosted($this->membership->fresh(), $admin))->toBe(0)
        ->and(AuditLog::query()->where('action', 'time.costed')->sole()->properties)->toBe(['entries' => 1]);
});

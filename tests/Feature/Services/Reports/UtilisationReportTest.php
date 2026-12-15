<?php

use App\Enums\UserRole;
use App\Models\Membership;
use App\Models\TimeEntry;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Reports\UtilisationReport;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-20 10:00', 'Asia/Kolkata'));
    $this->client = Workspace::factory()->create();
});

it('sets each member\'s billable client time against their capacity over the month\'s weekdays', function () {
    $riya = User::factory()->role(UserRole::AccountManager)->create(['name' => 'Riya Sen']);
    $arun = User::factory()->role(UserRole::Analyst)->create(['name' => 'Arun Rao']);
    Membership::query()->where('user_id', $arun->id)->sole()->update(['weekly_capacity_hours' => 20]);
    TimeEntry::factory()->forClient($this->client->id)->create(['user_id' => $riya->id, 'worked_on' => '2026-12-01', 'minutes' => 6900]);
    TimeEntry::factory()->forClient($this->client->id)->create(['user_id' => $riya->id, 'worked_on' => '2026-12-02', 'minutes' => 600, 'billable' => false]);
    TimeEntry::factory()->create(['user_id' => $riya->id, 'worked_on' => '2026-12-03', 'minutes' => 300]);
    TimeEntry::factory()->forClient($this->client->id)->create(['user_id' => $riya->id, 'worked_on' => '2026-11-30', 'minutes' => 999]);
    TimeEntry::factory()->forClient($this->client->id)->create(['user_id' => $riya->id, 'worked_on' => '2027-01-01', 'minutes' => 999]);

    $rows = app(UtilisationReport::class)->forMonth(CarbonImmutable::parse('2026-12-01', 'Asia/Kolkata'));

    expect($rows->keyBy('member')->get('Riya Sen'))->toBe([
        'user_id' => $riya->id,
        'member' => 'Riya Sen',
        'capacity_minutes' => 11_040,
        'logged_minutes' => 7800,
        'client_minutes' => 7500,
        'billable_minutes' => 6900,
        'utilisation' => 62.5,
    ])
        ->and($rows->keyBy('member')->get('Arun Rao'))->toMatchArray(['capacity_minutes' => 5_520, 'logged_minutes' => 0])
        ->and($rows->keyBy('member')->get('Arun Rao')['utilisation'])->toBe(0.0);
});

it('lists staff and anyone who logged time, never client users', function () {
    $client = User::factory()->role(UserRole::Client)->create(['name' => 'Client user']);
    $former = User::factory()->role(UserRole::Operations)->create(['name' => 'Former member']);
    Membership::query()->where('user_id', $former->id)->sole()->update(['is_active' => false]);
    TimeEntry::factory()->create(['user_id' => $former->id, 'worked_on' => '2026-12-01', 'minutes' => 60]);
    $quiet = User::factory()->role(UserRole::Operations)->create(['name' => 'Gone quiet']);
    Membership::query()->where('user_id', $quiet->id)->sole()->update(['is_active' => false]);

    $members = app(UtilisationReport::class)->forMonth(CarbonImmutable::parse('2026-12-01', 'Asia/Kolkata'))->pluck('member');

    expect($members)->toContain('Former member')->not->toContain('Client user')->not->toContain('Gone quiet');
});

it('counts only time on their clients for a member limited to some', function () {
    $riya = User::factory()->role(UserRole::AccountManager)->create(['name' => 'Riya Sen']);
    TimeEntry::factory()->forClient($this->client->id)->create(['user_id' => $riya->id, 'worked_on' => '2026-12-01', 'minutes' => 60]);
    TimeEntry::factory()->forClient(Workspace::factory()->create()->id)->create(['user_id' => $riya->id, 'worked_on' => '2026-12-01', 'minutes' => 30]);
    TimeEntry::factory()->create(['user_id' => $riya->id, 'worked_on' => '2026-12-01', 'minutes' => 15]);
    TenantContext::restrictToWorkspaces([$this->client->id]);

    expect(app(UtilisationReport::class)->forMonth(CarbonImmutable::parse('2026-12-01', 'Asia/Kolkata'))->keyBy('member')->get('Riya Sen'))
        ->toMatchArray(['logged_minutes' => 60, 'billable_minutes' => 60]);
});

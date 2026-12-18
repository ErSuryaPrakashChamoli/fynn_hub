<?php

use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Models\AuditLog;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Auth\Pages\Login;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-18 09:00', 'Asia/Kolkata'));
});

/**
 * @param  array{require_two_factor?: bool, session_hours?: ?int}  $rules
 */
function askOfMembers(Organization $organization, array $rules): void
{
    $organization->update(['settings' => [...$organization->settings ?? [], 'security' => $rules]]);
}

function signInWithPassword(User $user): void
{
    Livewire::test(Login::class)->fillForm(['email' => $user->email, 'password' => 'password'])->call('authenticate');
}

function dashboardOf(Organization $organization): string
{
    return route('filament.admin.pages.dashboard', ['tenant' => $organization]);
}

function setUpTwoFactor(User $user): User
{
    $user->forceFill(['app_authentication_secret' => 'JBSWY3DPEHPK3PXP'])->saveQuietly();

    return $user;
}

it('sends a member without two-factor authentication to their profile when the organization requires it', function (UserRole $role) {
    askOfMembers($this->organization, ['require_two_factor' => true]);
    $member = User::factory()->role($role)->create();

    $this->actingAs($member)->get(dashboardOf($this->organization))->assertRedirect(route('filament.admin.auth.profile'));

    Notification::assertNotified('Set up two-factor authentication');
    $this->get(route('filament.admin.auth.profile'))->assertOk();
})->with([UserRole::Owner, UserRole::AccountManager, UserRole::Client]);

it('lets a member in once they have set up two-factor authentication', function () {
    askOfMembers($this->organization, ['require_two_factor' => true]);

    $this->actingAs(setUpTwoFactor(User::factory()->role(UserRole::AccountManager)->create()))->get(dashboardOf($this->organization))->assertOk();
});

it('applies an organization\'s rules only to that organization', function () {
    askOfMembers($this->organization, ['require_two_factor' => true, 'session_hours' => 1]);
    $other = Organization::factory()->create();
    $member = User::factory()->role(UserRole::Owner)->create();
    Membership::query()->create(['organization_id' => $other->id, 'user_id' => $member->id, 'role' => UserRole::Owner, 'workspace_access' => WorkspaceAccess::All, 'is_active' => true]);

    $this->actingAs($member)->get(dashboardOf($other))->assertOk();
});

it('asks for a new sign-in once the organization\'s hours since the last one are over', function () {
    askOfMembers($this->organization, ['session_hours' => 8]);
    $member = User::factory()->role(UserRole::AccountManager)->create();
    signInWithPassword($member);
    session()->put('kept_for_this_sign_in', true);

    $this->travelTo(CarbonImmutable::parse('2026-12-18 16:59', 'Asia/Kolkata'));
    $this->get(dashboardOf($this->organization))->assertOk();

    $this->travelTo(CarbonImmutable::parse('2026-12-18 17:00', 'Asia/Kolkata'));
    $this->get(dashboardOf($this->organization))->assertRedirect(route('filament.admin.auth.login'));

    $this->assertGuest();
    expect(session()->has('kept_for_this_sign_in'))->toBeFalse();
    Notification::assertNotified('Sign in again');
    expect(AuditLog::query()->where('action', 'auth.session_expired')->sole())
        ->user_id->toBe($member->id)
        ->organization_id->toBe($this->organization->id);

    signInWithPassword($member);
    $this->get(dashboardOf($this->organization))->assertOk();
});

it('keeps someone signed in however long while the organization sets no limit', function () {
    $member = User::factory()->role(UserRole::AccountManager)->create();
    signInWithPassword($member);

    $this->travel(30)->days();

    $this->get(dashboardOf($this->organization))->assertOk();
});

it('does not take a remembered browser for a new sign-in', function (?int $hours, bool $letIn) {
    askOfMembers($this->organization, ['session_hours' => $hours]);
    $member = User::factory()->role(UserRole::AccountManager)->create();
    $guard = Auth::guard('web');

    $response = $this->withCookie($guard->getRecallerName(), $member->id.'|'.$member->remember_token.'|'.$guard->hashPasswordForCookie($member->password))
        ->get(dashboardOf($this->organization));

    $letIn ? $response->assertOk() : $response->assertRedirect(route('filament.admin.auth.login'));
    expect(Auth::check())->toBe($letIn);
})->with([
    'a limit set' => [8, false],
    'no limit' => [null, true],
]);

it('leaves the remembered sign-in of the person\'s other devices alone', function () {
    askOfMembers($this->organization, ['session_hours' => 8]);
    $member = User::factory()->role(UserRole::AccountManager)->create();
    $rememberToken = $member->remember_token;

    $this->actingAs($member)->get(dashboardOf($this->organization))->assertRedirect(route('filament.admin.auth.login'));

    expect($member->fresh()->remember_token)->toBe($rememberToken);
});

it('holds an open page to the rules too, not only a page being opened', function (array $rules, ?string $goesTo) {
    $member = User::factory()->role(UserRole::AccountManager)->create();
    $page = (string) $this->actingAs($member)->get(dashboardOf($this->organization))->assertOk()->getContent();
    preg_match('/wire:snapshot="([^"]+)"/', $page, $snapshot);
    askOfMembers($this->organization, $rules);

    $response = $this->withHeaders(['X-Livewire' => '1'])->postJson(app('livewire')->getUpdateUri(), [
        'components' => [['snapshot' => html_entity_decode($snapshot[1], ENT_QUOTES), 'updates' => [], 'calls' => []]],
    ]);

    $goesTo === null ? $response->assertOk() : $response->assertRedirect(route($goesTo));
})->with([
    'no rules' => [[], null],
    'a sign-in too old' => [['session_hours' => 8], 'filament.admin.auth.login'],
    'no two-factor authentication' => [['require_two_factor' => true], 'filament.admin.auth.profile'],
]);

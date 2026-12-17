<?php

use App\Enums\Permission;
use App\Enums\Plan;
use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Filament\Support\TeamMembers;
use App\Models\CustomRole;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use App\Services\Platform\CustomRoles;
use App\Services\Platform\MembershipManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->organization->update(['plan' => Plan::Agency]);
    $this->roles = app(CustomRoles::class);
    $this->admin = User::factory()->role(UserRole::Admin)->create();
});

it('gives a member with a custom role exactly the role\'s permissions', function () {
    $writer = $this->roles->save(null, 'Content writer', null, [Permission::ViewContent, Permission::ManageContent], $this->admin);
    $member = User::factory()->customRole($writer)->create();

    expect($member->hasPermission(Permission::ViewContent))->toBeTrue()
        ->and($member->hasPermission(Permission::ManageContent))->toBeTrue()
        ->and($member->hasPermission(Permission::ViewLeads))->toBeFalse()
        ->and($member->hasPermission(Permission::ApproveContent))->toBeFalse()
        ->and($member->currentMembership()->roleLabel())->toBe('Content writer');
});

it('changes what its members may do as soon as the role changes', function () {
    $writer = $this->roles->save(null, 'Content writer', null, [Permission::ViewContent], $this->admin);
    $member = User::factory()->customRole($writer)->create();

    $this->roles->save($writer, 'Content writer', null, [Permission::ViewContent, Permission::ApproveContent], $this->admin);
    $member->forgetResolvedMemberships();

    expect($member->hasPermission(Permission::ApproveContent))->toBeTrue();
});

it('never lets a custom role manage the organization or its members', function (Permission $power) {
    expect(fn () => $this->roles->save(null, 'Office manager', null, [Permission::ViewClients, $power], $this->admin))
        ->toThrow(ValidationException::class, 'cannot manage the organization or its members');

    $smuggled = CustomRole::factory()->create(['permissions' => [Permission::ViewClients, $power]]);
    $member = User::factory()->customRole($smuggled)->create();

    expect($member->hasPermission($power))->toBeFalse()
        ->and($member->hasPermission(Permission::ViewClients))->toBeTrue();
})->with([
    'managing members' => [Permission::ManageUsers],
    'managing the organization' => [Permission::ManageOrganization],
]);

it('refuses a role without permissions or with a name already taken, ignoring case', function () {
    $this->roles->save(null, 'Video editor', null, [Permission::ViewContent], $this->admin);

    expect(fn () => $this->roles->save(null, 'video EDITOR', null, [Permission::ViewContent], $this->admin))
        ->toThrow(ValidationException::class, 'Another role already has this name')
        ->and(fn () => $this->roles->save(null, 'Designer', null, [], $this->admin))
        ->toThrow(ValidationException::class, 'Choose at least one permission');
});

it('offers custom roles only on plans that include them', function () {
    $this->organization->update(['plan' => Plan::Trial]);

    expect(fn () => $this->roles->save(null, 'Designer', null, [Permission::ViewContent], $this->admin))
        ->toThrow(ValidationException::class, 'not included in your plan');
});

it('installs the standard production roles once', function () {
    expect($this->roles->installStandardRoles($this->admin))->toBe(7)
        ->and($this->roles->installStandardRoles($this->admin))->toBe(0)
        ->and(CustomRole::query()->pluck('name')->all())->toContain('Content writer', 'Graphic designer', 'Video editor', 'Social media executive', 'Reviewer', 'Marketing manager', 'Marketing head');

    $reviewer = CustomRole::query()->where('name', 'Reviewer')->sole();

    expect($reviewer->grants(Permission::ApproveContent))->toBeTrue()
        ->and($reviewer->grants(Permission::ViewLeads))->toBeFalse();
});

it('keeps a role while a member or a pending invitation holds it', function () {
    Notification::fake();
    $designer = $this->roles->save(null, 'Designer', null, [Permission::ViewContent], $this->admin);
    $member = User::factory()->customRole($designer)->create();

    expect(fn () => $this->roles->delete($designer))->toThrow(ValidationException::class, 'Members still hold this role');

    app(MembershipManager::class)->update(Membership::query()->where('user_id', $member->id)->sole(), UserRole::Analyst, WorkspaceAccess::All, [], true, $this->admin);
    [$invitation] = app(MembershipManager::class)->invite($this->organization, 'new@example.com', UserRole::Custom, WorkspaceAccess::All, [], $this->admin, $designer);

    expect(fn () => $this->roles->delete($designer))->toThrow(ValidationException::class, 'A pending invitation offers this role');

    app(MembershipManager::class)->revoke($invitation, $this->admin);
    $this->roles->delete($designer);

    expect(CustomRole::query()->exists())->toBeFalse()
        ->and($invitation->refresh()->custom_role_id)->toBeNull();
});

it('invites a person with a custom role and gives it to them on acceptance', function () {
    Notification::fake();
    $editor = $this->roles->save(null, 'Video editor', null, [Permission::ViewContent, Permission::ManageAssets], $this->admin);
    $manager = app(MembershipManager::class);

    [$invitation] = $manager->invite($this->organization, 'editor@example.com', UserRole::Custom, WorkspaceAccess::All, [], $this->admin, $editor);
    $person = User::factory()->create(['email' => 'editor@example.com']);
    $membership = $manager->accept($invitation, $person);

    expect($membership->role)->toBe(UserRole::Custom)
        ->and($membership->custom_role_id)->toBe($editor->id)
        ->and($person->hasPermission(Permission::ManageAssets))->toBeTrue();
});

it('needs a custom role of the same organization with the custom role, and none with any other', function () {
    Notification::fake();
    $manager = app(MembershipManager::class);
    $otherRole = TenantContext::run(Organization::factory()->plan(Plan::Agency)->create(), fn (): CustomRole => CustomRole::factory()->create());
    $ownRole = CustomRole::factory()->create();

    expect(fn () => $manager->invite($this->organization, 'a@example.com', UserRole::Custom, WorkspaceAccess::All, [], $this->admin))
        ->toThrow(ValidationException::class, 'Choose one of your roles')
        ->and(fn () => $manager->invite($this->organization, 'a@example.com', UserRole::Custom, WorkspaceAccess::All, [], $this->admin, $otherRole))
        ->toThrow(ValidationException::class, 'Choose one of your roles')
        ->and(fn () => $manager->invite($this->organization, 'a@example.com', UserRole::Analyst, WorkspaceAccess::All, [], $this->admin, $ownRole))
        ->toThrow(ValidationException::class, 'Only the custom role');
});

it('lists members whose custom role allows the work among those it can be assigned to', function () {
    $designer = $this->roles->save(null, 'Designer', null, [Permission::ViewContent, Permission::ManageContent], $this->admin);
    $reviewer = $this->roles->save(null, 'Reviewer', null, [Permission::ViewContent], $this->admin);
    $maker = User::factory()->customRole($designer)->create(['name' => 'Dev the designer']);
    $checker = User::factory()->customRole($reviewer)->create(['name' => 'Ria the reviewer']);

    expect(TeamMembers::options(Permission::ManageContent))->toHaveKey($maker->id)
        ->not->toHaveKey($checker->id);
});

<?php

namespace App\Services\Platform;

use App\Enums\Feature;
use App\Enums\Permission;
use App\Models\CustomRole;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * An organization's own roles, built from the permission list. Saving
 * checks the plan, the name and that every permission may be granted;
 * a role still held by a member or a pending invitation cannot be deleted.
 */
class CustomRoles
{
    public function __construct(private Entitlements $entitlements) {}

    /**
     * The production roles an agency usually needs (tracker P1-23), ready to
     * install and adjust.
     *
     * @return array<string, array{description: string, permissions: list<Permission>}>
     */
    public static function standardRoles(): array
    {
        $production = [Permission::ViewClients, Permission::ViewDelivery, Permission::ViewContent, Permission::ManageContent, Permission::ManageAssets, Permission::LogTime];
        $manager = [
            Permission::ViewClients, Permission::ManageRequests, Permission::ViewDelivery, Permission::ManageDelivery,
            Permission::ViewContent, Permission::ManageContent, Permission::ApproveContent, Permission::ManageAssets,
            Permission::ManageSocial, Permission::ViewMarketing, Permission::ManageMarketing, Permission::ViewReports,
            Permission::ExportReports, Permission::LogTime,
        ];

        return [
            'Content writer' => ['description' => 'Writes captions, scripts and copy for content items.', 'permissions' => $production],
            'Graphic designer' => ['description' => 'Designs creatives and uploads them to the asset library.', 'permissions' => $production],
            'Video editor' => ['description' => 'Edits videos and uploads them to the asset library.', 'permissions' => $production],
            'Social media executive' => ['description' => 'Prepares and schedules posts on the clients\' social accounts.', 'permissions' => [...$production, Permission::ManageSocial, Permission::ViewMarketing]],
            'Reviewer' => ['description' => 'Reviews content internally before the client sees it.', 'permissions' => [Permission::ViewClients, Permission::ViewDelivery, Permission::ViewContent, Permission::ApproveContent, Permission::LogTime]],
            'Marketing manager' => ['description' => 'Runs delivery, content, social and campaigns for clients.', 'permissions' => $manager],
            'Marketing head' => ['description' => 'Oversees marketing, services and their results.', 'permissions' => [...$manager, Permission::ViewLeads, Permission::ManageServices, Permission::ViewFinance]],
        ];
    }

    /**
     * Create a role, or change one, in the current organization. Changing a
     * role changes what its members may do at once.
     *
     * @param  list<Permission>  $permissions
     */
    public function save(?CustomRole $role, string $name, ?string $description, array $permissions, User $actor): CustomRole
    {
        $organization = TenantContext::organization();

        if (! $this->entitlements->allows(Feature::CustomRoles, $organization)) {
            throw ValidationException::withMessages(['name' => 'Custom roles are not included in your plan.']);
        }

        $name = Str::squish($name);

        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Give the role a name.']);
        }

        $taken = CustomRole::query()
            ->whereRaw('LOWER(name) = ?', [Str::lower($name)])
            ->when($role !== null, fn ($query) => $query->whereKeyNot($role->getKey()))
            ->exists();

        if ($taken) {
            throw ValidationException::withMessages(['name' => 'Another role already has this name.']);
        }

        $permissions = array_values(array_unique($permissions, SORT_REGULAR));

        if ($permissions === []) {
            throw ValidationException::withMessages(['permissions' => 'Choose at least one permission.']);
        }

        $notGrantable = array_filter($permissions, fn (Permission $permission): bool => ! in_array($permission, CustomRole::grantablePermissions(), true));

        if ($notGrantable !== []) {
            throw ValidationException::withMessages(['permissions' => 'A custom role cannot manage the organization or its members.']);
        }

        $role ??= new CustomRole;
        $role->fill([
            'name' => $name,
            'description' => filled($description) ? trim((string) $description) : null,
            'permissions' => $permissions,
        ])->save();

        $actor->forgetResolvedMemberships();

        return $role;
    }

    /**
     * Delete a role nobody holds and no pending invitation offers.
     */
    public function delete(CustomRole $role): void
    {
        DB::transaction(function () use ($role): void {
            $locked = CustomRole::query()->whereKey($role->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->memberships()->exists()) {
                throw ValidationException::withMessages(['role' => 'Members still hold this role. Give them another role first.']);
            }

            if ($locked->invitations()->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', now())->exists()) {
                throw ValidationException::withMessages(['role' => 'A pending invitation offers this role. Revoke it first.']);
            }

            $locked->invitations()->update(['custom_role_id' => null]);
            $locked->delete();
        });
    }

    /**
     * Add the standard production roles the organization does not have yet
     * (by name), leaving existing ones as they are.
     *
     * @return int the roles added
     */
    public function installStandardRoles(User $actor): int
    {
        $existing = CustomRole::query()->pluck('name')->map(fn (string $name): string => Str::lower($name))->all();
        $added = 0;

        foreach (self::standardRoles() as $name => $definition) {
            if (in_array(Str::lower($name), $existing, true)) {
                continue;
            }

            $this->save(null, $name, $definition['description'], $definition['permissions'], $actor);
            $added++;
        }

        return $added;
    }
}

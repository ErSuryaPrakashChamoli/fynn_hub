<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\RecordsAuditTrail;
use App\Enums\Permission;
use Database\Factories\CustomRoleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\AsEnumCollection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * A role an organization defines from the permission list, such as a
 * content writer or video editor. Members holding the `custom` role get
 * exactly these permissions; the powers that control the organization and
 * its members are never among them (see grantablePermissions()).
 *
 * @property Collection<int, Permission> $permissions
 */
#[Fillable(['organization_id', 'name', 'description', 'permissions'])]
class CustomRole extends Model
{
    /** @use HasFactory<CustomRoleFactory> */
    use BelongsToOrganization, HasFactory, RecordsAuditTrail;

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'permissions' => AsEnumCollection::of(Permission::class),
        ];
    }

    /**
     * The permissions a custom role may hold: every staff permission except
     * changing the organization and managing its members, so nobody with a
     * custom role can widen their own access.
     *
     * @return list<Permission>
     */
    public static function grantablePermissions(): array
    {
        return array_values(array_filter(
            Permission::cases(),
            fn (Permission $permission): bool => ! $permission->isClientOnly()
                && ! in_array($permission, [Permission::ManageOrganization, Permission::ManageUsers], true),
        ));
    }

    public function grants(Permission $permission): bool
    {
        return in_array($permission, self::grantablePermissions(), true)
            && $this->permissions->contains($permission);
    }

    /**
     * @return HasMany<Membership, $this>
     */
    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class);
    }

    /**
     * @return HasMany<Invitation, $this>
     */
    public function invitations(): HasMany
    {
        return $this->hasMany(Invitation::class);
    }
}

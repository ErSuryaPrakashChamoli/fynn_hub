<?php

namespace Database\Factories;

use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Models\CustomRole;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
        ];
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }

    /**
     * Make the user an owner of the current organization (all permissions).
     */
    public function admin(): static
    {
        return $this->role(UserRole::Owner);
    }

    /**
     * Give the user this role in an organization: the given one, else the
     * current tenant, else a new organization.
     */
    public function role(UserRole $role, ?Organization $organization = null, WorkspaceAccess $access = WorkspaceAccess::All): static
    {
        return $this->afterCreating(function (User $user) use ($role, $organization, $access): void {
            $organization ??= TenantContext::organization() ?? Organization::factory()->create();

            Membership::query()->create([
                'organization_id' => $organization->getKey(),
                'user_id' => $user->getKey(),
                'role' => $role,
                'workspace_access' => $access,
                'is_active' => true,
                'joined_at' => now(),
            ]);

            $user->forgetResolvedMemberships();
        });
    }

    /**
     * Give the user one of the organization's own roles.
     */
    public function customRole(CustomRole $customRole, WorkspaceAccess $access = WorkspaceAccess::All): static
    {
        return $this->afterCreating(function (User $user) use ($customRole, $access): void {
            Membership::query()->create([
                'organization_id' => $customRole->organization_id,
                'user_id' => $user->getKey(),
                'role' => UserRole::Custom,
                'custom_role_id' => $customRole->getKey(),
                'workspace_access' => $access,
                'is_active' => true,
                'joined_at' => now(),
            ]);

            $user->forgetResolvedMemberships();
        });
    }

    /**
     * Make the user an FLI platform administrator.
     */
    public function platformAdmin(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_platform_admin' => true,
        ]);
    }

    /**
     * Indicate that the account is deactivated.
     */
    public function inactive(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_active' => false,
        ]);
    }
}

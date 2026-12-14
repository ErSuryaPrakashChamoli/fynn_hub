<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Models\Membership;
use App\Models\User;
use App\Services\Platform\OrganizationProvisioner;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class AdminUserSeeder extends Seeder
{
    /**
     * Create the admin user from the configured credentials, or promote the
     * existing user with that email. An existing user's password is kept.
     */
    public function run(): void
    {
        $admin = User::firstOrNew(['email' => config('app.admin.email')]);
        $generatedPassword = null;

        if (! $admin->exists) {
            $configuredPassword = config('app.admin.password');
            $generatedPassword = blank($configuredPassword) ? Str::password(16) : null;

            $admin->name = config('app.admin.name');
            $admin->password = $generatedPassword ?? $configuredPassword;
            $admin->email_verified_at = now();
        }

        $admin->forceFill(['is_platform_admin' => true, 'is_active' => true])->save();

        $organization = app(OrganizationProvisioner::class)->ensureDefault();

        Membership::query()->updateOrCreate(
            ['organization_id' => $organization->getKey(), 'user_id' => $admin->getKey()],
            ['role' => UserRole::Owner, 'workspace_access' => WorkspaceAccess::All, 'is_active' => true, 'joined_at' => now()],
        );

        if ($generatedPassword !== null) {
            $this->command?->warn("Admin [{$admin->email}] created with generated password: {$generatedPassword}");
        }
    }
}

<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\User;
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

        $admin->role = UserRole::Admin;
        $admin->save();

        if ($generatedPassword !== null) {
            $this->command?->warn("Admin [{$admin->email}] created with generated password: {$generatedPassword}");
        }
    }
}

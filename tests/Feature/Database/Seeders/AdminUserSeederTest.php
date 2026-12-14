<?php

use App\Enums\UserRole;
use App\Models\User;
use Database\Seeders\AdminUserSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(LazilyRefreshDatabase::class);

it('creates a verified admin from the configured credentials', function () {
    config([
        'app.admin.name' => 'Head Admin',
        'app.admin.email' => 'head@fynnhub.test',
        'app.admin.password' => 'configured-secret',
    ]);

    $this->artisan('db:seed', ['--class' => AdminUserSeeder::class])
        ->doesntExpectOutputToContain('generated password')
        ->assertSuccessful();

    $admin = User::query()->sole();
    expect($admin)
        ->name->toBe('Head Admin')
        ->email->toBe('head@fynnhub.test')
        ->role->toBe(UserRole::Admin)
        ->email_verified_at->not->toBeNull();
    expect(Hash::check('configured-secret', $admin->password))->toBeTrue();
});

it('generates and prints a password when none is configured', function () {
    config([
        'app.admin.email' => 'head@fynnhub.test',
        'app.admin.password' => null,
    ]);

    $this->artisan('db:seed', ['--class' => AdminUserSeeder::class])
        ->expectsOutputToContain('Admin [head@fynnhub.test] created with generated password:')
        ->assertSuccessful();

    expect(User::query()->sole()->role)->toBe(UserRole::Admin);
});

it('promotes an existing user to admin without changing their password', function () {
    $user = User::factory()->create(['email' => 'head@fynnhub.test']);
    $originalPasswordHash = $user->password;
    config([
        'app.admin.email' => 'head@fynnhub.test',
        'app.admin.password' => 'configured-secret',
    ]);

    $this->artisan('db:seed', ['--class' => AdminUserSeeder::class])
        ->doesntExpectOutputToContain('generated password')
        ->assertSuccessful();

    expect(User::query()->count())->toBe(1);
    expect($user->refresh())
        ->role->toBe(UserRole::Admin)
        ->password->toBe($originalPasswordHash);
});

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
        ->is_platform_admin->toBeTrue()
        ->email_verified_at->not->toBeNull();
    expect($admin->memberships()->sole())
        ->role->toBe(UserRole::Owner)
        ->organization->slug->toBe(config('fynnhub.default_organization.slug'));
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

    expect(User::query()->sole()->memberships()->sole()->role)->toBe(UserRole::Owner);
});

it('makes an existing user the platform admin and default owner without changing their password', function () {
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
        ->is_platform_admin->toBeTrue()
        ->password->toBe($originalPasswordHash);
    expect($user->memberships()->sole()->role)->toBe(UserRole::Owner);
});

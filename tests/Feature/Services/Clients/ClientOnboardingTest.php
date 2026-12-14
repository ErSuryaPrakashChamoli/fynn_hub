<?php

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Clients\ClientOnboarding;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->onboarding = app(ClientOnboarding::class);
    $this->manager = User::factory()->role(UserRole::AccountManager)->create();
});

it('uses the organization\'s own checklist when it has one, and never duplicates it', function () {
    $this->organization->update(['settings' => ['onboarding_checklist' => ['Contract signed', ' ', 'Kick-off held']]]);
    $workspace = Workspace::factory()->create();

    expect($this->onboarding->start($workspace))->toBe(2)
        ->and($this->onboarding->start($workspace))->toBe(0)
        ->and($workspace->onboardingTasks()->pluck('title')->all())->toBe(['Contract signed', 'Kick-off held']);
});

it('records the client as onboarded when the last task is done, and not before', function () {
    $workspace = Workspace::factory()->create();
    $this->organization->update(['settings' => ['onboarding_checklist' => ['First', 'Second']]]);
    $this->onboarding->start($workspace);
    [$first, $second] = $workspace->onboardingTasks()->get()->all();

    $this->onboarding->complete($first, $this->manager);
    expect($workspace->fresh()->onboarding_completed_at)->toBeNull();

    $this->onboarding->complete($second, $this->manager);
    expect($workspace->fresh()->onboarding_completed_at)->not->toBeNull()
        ->and($second->fresh()->completed_by_user_id)->toBe($this->manager->id)
        ->and(AuditLog::query()->where('action', 'client.onboarding_completed')->count())->toBe(1);

    $this->onboarding->reopen($second);
    expect($workspace->fresh()->onboarding_completed_at)->toBeNull()
        ->and($this->onboarding->progress($workspace))->toBe(['done' => 1, 'total' => 2]);
});

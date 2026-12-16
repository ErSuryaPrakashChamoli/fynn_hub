<?php

use App\Enums\DistributionStrategy;
use App\Enums\IntegrationProvider;
use App\Enums\UserRole;
use App\Filament\Resources\DistributionPolicies\DistributionPolicyResource;
use App\Filament\Resources\DistributionPolicies\Pages\CreateDistributionPolicy;
use App\Filament\Resources\DistributionPolicies\Pages\EditDistributionPolicy;
use App\Filament\Resources\DistributionPolicies\Pages\ListDistributionPolicies;
use App\Filament\Resources\DistributionPolicies\RelationManagers\VersionsRelationManager;
use App\Models\DistributionPolicy;
use App\Models\Lead;
use App\Models\LmsEmployee;
use App\Models\User;
use App\Services\Distribution\PolicyManager;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

it('creates a weighted policy whose weights add up to 100 as version 1', function () {
    $this->actingAs(User::factory()->role(UserRole::Operations)->create());

    Livewire::test(CreateDistributionPolicy::class)
        ->fillForm([
            'name' => 'Top performers first',
            'priority' => 10,
            'is_active' => true,
            'strategy' => DistributionStrategy::Weighted->value,
            'fallback_strategy' => DistributionStrategy::LmsDirect->value,
            'settings.weights.conversion_rate' => 60,
            'settings.weights.capacity_headroom' => 40,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(DistributionPolicy::query()->sole())
        ->name->toBe('Top performers first')
        ->current_version->toBe(1)
        ->and(DistributionPolicy::query()->sole()->currentVersion->setting('weights'))->toBe(['conversion_rate' => 60, 'capacity_headroom' => 40]);
});

it('does not save weights that miss 100 and says why', function () {
    $this->actingAs(User::factory()->role(UserRole::Admin)->create());

    Livewire::test(CreateDistributionPolicy::class)
        ->fillForm([
            'name' => 'Off by one',
            'priority' => 10,
            'strategy' => DistributionStrategy::Weighted->value,
            'fallback_strategy' => DistributionStrategy::LmsDirect->value,
            'settings.weights.conversion_rate' => 60,
            'settings.weights.capacity_headroom' => 39,
        ])
        ->call('create')
        ->assertNotified('Not saved');

    expect(DistributionPolicy::query()->count())->toBe(0);
});

it('records a new version when the routing rules change', function () {
    $this->actingAs(User::factory()->role(UserRole::Admin)->create());
    $policy = DistributionPolicy::factory()->fcfs()->create();

    Livewire::test(EditDistributionPolicy::class, ['record' => $policy->getRouteKey()])
        ->fillForm(['strategy' => DistributionStrategy::OpenPool->value, 'settings.claim_window_minutes' => 20])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($policy->fresh())
        ->current_version->toBe(2)
        ->strategy->toBe(DistributionStrategy::OpenPool)
        ->and($policy->fresh()->currentVersion->setting('claim_window_minutes'))->toBe(20);
});

it('previews each employee\'s chance without assigning anything', function () {
    $this->actingAs(User::factory()->role(UserRole::Admin)->create());
    connectLms(IntegrationProvider::Simulated);
    LmsEmployee::query()->create(['lms_employee_id' => 'E-1', 'name' => 'Ana Rao']);
    LmsEmployee::query()->create(['lms_employee_id' => 'E-2', 'name' => 'Ben Iyer']);
    $lead = Lead::factory()->create();
    $policy = DistributionPolicy::factory()->weighted(['capacity_headroom' => 100])->create();

    Livewire::test(ListDistributionPolicies::class)
        ->mountAction(TestAction::make('simulate')->table($policy))
        ->assertMountedActionModalSeeHtml(['Sample lead '.$lead->reference, 'Ana Rao', 'Ben Iyer', '50%', '1,000 draws']);

    expect($lead->distributionDecisions()->exists())->toBeFalse();
});

it('keeps distribution policies from members without the permission', function () {
    $this->actingAs(User::factory()->role(UserRole::Analyst)->create());

    $this->get(DistributionPolicyResource::getUrl('index'))->assertForbidden();
});

it('restores an earlier version from the version history', function () {
    $this->actingAs(User::factory()->role(UserRole::Admin)->create());
    $policy = DistributionPolicy::factory()->fcfs()->create();
    app(PolicyManager::class)->save($policy, ['name' => $policy->name, 'is_active' => true, 'strategy' => 'open_pool'], User::factory()->admin()->create());

    Livewire::test(VersionsRelationManager::class, ['ownerRecord' => $policy->fresh(), 'pageClass' => EditDistributionPolicy::class])
        ->callAction(TestAction::make('restore')->table($policy->versions()->where('version', 1)->sole()))
        ->assertNotified('Restored as v3');

    expect($policy->fresh())
        ->current_version->toBe(3)
        ->strategy->toBe(DistributionStrategy::Fcfs);
});

it('warns when a saved policy can take the same leads as another of equal priority', function () {
    $this->actingAs(User::factory()->role(UserRole::Admin)->create());
    $older = DistributionPolicy::factory()->create(['name' => 'Website leads', 'priority' => 10]);

    Livewire::test(CreateDistributionPolicy::class)
        ->fillForm([
            'name' => 'Night pool',
            'priority' => 10,
            'is_active' => true,
            'strategy' => DistributionStrategy::OpenPool->value,
            'fallback_strategy' => DistributionStrategy::LmsDirect->value,
        ])
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertNotified(Notification::make()
            ->title('Overlaps with another policy')
            ->body('"Website leads" can take the same leads at the same priority (10). When policies of equal priority both match a lead, the older one is applied: "Website leads". Give one of them a different priority to decide which comes first.')
            ->warning()
            ->persistent());

    $newer = DistributionPolicy::query()->where('name', 'Night pool')->sole();

    Livewire::test(ListDistributionPolicies::class)
        ->assertTableColumnStateSet('overlaps', ['Night pool'], $older)
        ->assertTableColumnStateSet('overlaps', ['Website leads'], $newer);

    Livewire::test(EditDistributionPolicy::class, ['record' => $newer->getRouteKey()])
        ->fillForm(['priority' => 5])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertNotNotified('Overlaps with another policy');
});

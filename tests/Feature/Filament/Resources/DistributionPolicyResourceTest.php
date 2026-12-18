<?php

use App\Enums\DecisionOutcome;
use App\Enums\DistributionStrategy;
use App\Enums\IntegrationProvider;
use App\Enums\UserRole;
use App\Filament\Resources\DistributionPolicies\DistributionPolicyResource;
use App\Filament\Resources\DistributionPolicies\Pages\CreateDistributionPolicy;
use App\Filament\Resources\DistributionPolicies\Pages\EditDistributionPolicy;
use App\Filament\Resources\DistributionPolicies\Pages\ListDistributionPolicies;
use App\Filament\Resources\DistributionPolicies\Pages\ReplayDistributionPolicy;
use App\Filament\Resources\DistributionPolicies\RelationManagers\VersionsRelationManager;
use App\Models\DistributionDecision;
use App\Models\DistributionPolicy;
use App\Models\Lead;
use App\Models\LmsEmployee;
use App\Models\MarketingCampaign;
use App\Models\User;
use App\Services\Distribution\PolicyManager;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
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

it('makes a policy for outside working hours, and starts its release when work starts', function () {
    $this->organization->update(['settings' => ['working_hours' => ['days' => [1, 2, 6], 'from' => '10:00', 'to' => '19:00']]]);
    $this->actingAs(User::factory()->role(UserRole::Admin)->create());

    Livewire::test(CreateDistributionPolicy::class)
        ->assertSee('Mon, Tue, Sat 10:00–19:00, as set in Organization settings.')
        ->assertFormFieldVisible('conditions.schedule.days')
        ->fillForm(['name' => 'Night pool', 'priority' => 10, 'strategy' => DistributionStrategy::OddHourPool->value, 'conditions.schedule.hours' => 'outside'])
        ->assertFormFieldHidden('conditions.schedule.days')
        ->assertFormFieldHidden('conditions.schedule.from')
        ->assertFormFieldHidden('conditions.schedule.to')
        ->assertFormFieldHidden('conditions.schedule.holidays')
        ->assertSchemaStateSet(['settings.release_at' => '10:00'])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(DistributionPolicy::query()->sole())
        ->conditions->toBe(['schedule' => ['hours' => 'outside']])
        ->and(DistributionPolicy::query()->sole()->currentVersion->setting('release_at'))->toBe('10:00');
});

it('offers the working-hours rule only once the organization has set working hours', function () {
    $this->actingAs(User::factory()->role(UserRole::Admin)->create());

    Livewire::test(CreateDistributionPolicy::class)
        ->assertFormFieldDisabled('conditions.schedule.hours')
        ->assertSee('Set the working hours in Organization settings to use them here.');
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

it('creates a policy for a campaign\'s leads that chooses among the teams the LMS has named', function () {
    $this->actingAs(User::factory()->role(UserRole::Admin)->create());
    $campaign = MarketingCampaign::factory()->create(['name' => 'Diwali home loans']);
    DistributionDecision::query()->create([
        'lead_id' => Lead::factory()->create()->id,
        'strategy' => DistributionStrategy::Fcfs,
        'outcome' => DecisionOutcome::Confirmed,
        'decided_at' => now(),
        'candidates' => [['lms_employee_id' => 'E-1', 'team' => 'South'], ['lms_employee_id' => 'E-2', 'team' => 'north'], ['lms_employee_id' => 'E-3', 'team' => 'North'], ['lms_employee_id' => 'E-4', 'team' => null]],
    ]);

    Livewire::test(CreateDistributionPolicy::class)
        ->fillForm(['strategy' => DistributionStrategy::OpenPool->value, 'fallback_strategy' => DistributionStrategy::LmsDirect->value])
        ->assertFormFieldHidden('settings.teams')
        ->fillForm([
            'name' => 'Diwali leads to the South team',
            'priority' => 10,
            'is_active' => true,
            'strategy' => DistributionStrategy::Fcfs->value,
            'settings.teams' => ['South'],
            'conditions.marketing_campaign_ids' => [$campaign->id],
        ])
        ->assertFormFieldVisible('settings.teams')
        ->assertFormFieldExists('settings.teams', fn (TagsInput $field): bool => $field->getSuggestions() === ['north', 'South'])
        ->assertFormFieldExists('conditions.marketing_campaign_ids', fn (Select $field): bool => $field->getOptions() === [$campaign->id => "Diwali home loans ({$campaign->workspace->name})"])
        ->call('create')
        ->assertHasNoFormErrors();

    $version = DistributionPolicy::query()->sole()->currentVersion;

    expect($version->conditions)->toBe(['marketing_campaign_ids' => [$campaign->id]])
        ->and($version->setting('teams'))->toBe(['South']);
});

it('previews only the employees of the policy\'s teams and says how many it leaves out', function () {
    $this->actingAs(User::factory()->role(UserRole::Admin)->create());
    connectLms(IntegrationProvider::Simulated)->update(['settings' => ['simulation' => ['teams' => ['E-1' => 'North', 'E-2' => 'South']]]]);
    LmsEmployee::query()->create(['lms_employee_id' => 'E-1', 'name' => 'Ana Rao']);
    LmsEmployee::query()->create(['lms_employee_id' => 'E-2', 'name' => 'Ben Iyer']);
    Lead::factory()->create();
    $policy = DistributionPolicy::factory()->fcfs()->teams(['South'])->create();

    Livewire::test(ListDistributionPolicies::class)
        ->mountAction(TestAction::make('simulate')->table($policy))
        ->assertMountedActionModalSeeHtml(['Only employees of the teams South.', '1 other eligible employee is left out.', 'Ben Iyer'])
        ->assertMountedActionModalDontSeeHtml('Ana Rao');
});

it('replays the saved version over past leads on its own page without saving anything', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00', 'UTC'));
    $this->actingAs(User::factory()->role(UserRole::Operations)->create());
    $policy = DistributionPolicy::factory()->fcfs()->create(['name' => 'Rota']);
    $lead = Lead::factory()->create(['received_at' => CarbonImmutable::parse('2026-12-02 10:00', TenantContext::timezone())->utc()]);
    DistributionDecision::query()->create([
        'lead_id' => $lead->getKey(),
        'strategy' => DistributionStrategy::LmsDirect,
        'outcome' => DecisionOutcome::Confirmed,
        'candidates' => [['lms_employee_id' => 'E-1', 'name' => 'Ana Rao'], ['lms_employee_id' => 'E-2', 'name' => 'Ben Iyer', 'active_leads' => 5, 'max_active_leads' => 5]],
        'confirmed_lms_employee_id' => 'E-2',
        'decided_at' => $lead->received_at,
    ]);
    $lead->lmsState()->create(['assignee_lms_id' => 'E-2', 'assignee_name' => 'Ben Iyer']);

    Livewire::test(ReplayDistributionPolicy::class, ['record' => $policy->getKey()])
        ->assertSee('Replay Rota v1')
        ->assertFormSet(['from' => '2026-11-15', 'until' => '2026-12-15', 'seed' => 1])
        ->fillForm(['seed' => 3])
        ->callAction('replay')
        ->assertHasNoFormErrors()
        ->assertSee(['seed 3', '1 of 1 routed lead.', 'Another employee', 'Got them', 'In the replay', $lead->reference, '2 Dec 2026, 10:00', 'No policy → Ben Iyer', 'Ana Rao']);

    expect(DistributionDecision::query()->count())->toBe(1);
});

it('says when a replay was cut short and how many of the policy\'s leads would go elsewhere', function () {
    $this->actingAs(User::factory()->role(UserRole::Admin)->create());

    Livewire::test(ReplayDistributionPolicy::class, ['record' => DistributionPolicy::factory()->create()->getKey()])
        ->set('result', [
            'from' => '2026-12-01', 'until' => '2026-12-07', 'seed' => 1, 'strategy' => 'Open pool', 'fallback' => 'Let the LMS assign',
            'leads' => 2000, 'capped' => true, 'taken' => 1990, 'released' => 2, 'taken_from' => [],
            'results' => ['same' => 0, 'different' => 0, 'nobody_free' => 0, 'pool' => 1990, 'lms' => 0, 'no_list' => 0],
            'employees' => [], 'changes' => [],
        ])
        ->assertSee(['1,990 of 2,000 routed leads.', '2 leads this policy routed would now go elsewhere.', 'Only the first 2,000 leads of these days were replayed.', 'Published to the pool'])
        ->assertDontSee('Same employee');
});

it('refuses a replay that ends before it starts or reaches past today', function (array $dates, array $errors) {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00', 'UTC'));
    $this->actingAs(User::factory()->role(UserRole::Admin)->create());

    Livewire::test(ReplayDistributionPolicy::class, ['record' => DistributionPolicy::factory()->create()->getKey()])
        ->fillForm($dates)
        ->callAction('replay')
        ->assertHasFormErrors($errors)
        ->assertSet('result', null);
})->with([
    'ends before it starts' => [['from' => '2026-12-10', 'until' => '2026-12-09'], ['until' => 'after_or_equal']],
    'reaches past today' => [['from' => '2026-12-10', 'until' => '2026-12-16'], ['until']],
]);

it('opens the replay from the list and from the policy', function () {
    $this->actingAs(User::factory()->role(UserRole::Admin)->create());
    $policy = DistributionPolicy::factory()->create();
    $url = DistributionPolicyResource::getUrl('replay', ['record' => $policy]);

    Livewire::test(ListDistributionPolicies::class)->assertActionHasUrl(TestAction::make('replay')->table($policy), $url);
    Livewire::test(EditDistributionPolicy::class, ['record' => $policy->getKey()])->assertActionHasUrl('replay', $url);
    $this->get($url)->assertOk();
});

it('keeps the replay from members without the permission', function () {
    $this->actingAs(User::factory()->role(UserRole::Analyst)->create());

    $this->get(DistributionPolicyResource::getUrl('replay', ['record' => DistributionPolicy::factory()->create()]))->assertForbidden();
});

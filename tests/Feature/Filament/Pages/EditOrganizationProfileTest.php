<?php

use App\Enums\Plan;
use App\Enums\UserRole;
use App\Filament\Pages\Tenancy\EditOrganizationProfile;
use App\Models\AuditLog;
use App\Models\DistributionPolicy;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use App\Services\Ai\AiAssistant;
use App\Services\Platform\OrganizationSecurity;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

it('keeps the holiday calendar sorted, without repeats, next to the other settings', function () {
    $this->actingAs(User::factory()->role(UserRole::Owner)->create());
    $this->organization->update(['settings' => ['alert_email' => 'ops@example.test']]);

    Livewire::test(EditOrganizationProfile::class)
        ->fillForm(['settings.holidays' => ['2026-12-25', '2026-01-26', '2026-12-25']])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->organization->fresh()->settings)->toMatchArray([
        'alert_email' => 'ops@example.test',
        'holidays' => ['2026-01-26', '2026-12-25'],
    ]);
});

it('saves the review threshold as a number and keeps reviewing data problems on by default', function () {
    $this->actingAs(User::factory()->role(UserRole::Owner)->create());

    Livewire::test(EditOrganizationProfile::class)
        ->assertSchemaStateSet(['settings.review.data_problems' => true])
        ->fillForm(['settings.review.quality_below' => '40'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->organization->fresh())
        ->reviewQualityThreshold()->toBe(40)
        ->reviewsDataProblems()->toBeTrue();
});

it('refuses a holiday that is not a YYYY-MM-DD date', function () {
    $this->actingAs(User::factory()->role(UserRole::Owner)->create());

    Livewire::test(EditOrganizationProfile::class)
        ->fillForm(['settings.holidays' => ['25/12/2026']])
        ->call('save')
        ->assertHasFormErrors(['settings.holidays.0']);
});

it('switches AI drafting on and off, recording who did it', function () {
    aiAnswers();
    $owner = User::factory()->role(UserRole::Owner)->create();
    $this->actingAs($owner);

    Livewire::test(EditOrganizationProfile::class)
        ->assertSchemaStateSet(['settings.ai.enabled' => false])
        ->fillForm(['settings.ai.enabled' => true])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->organization->fresh()->settings['ai'])->toMatchArray(['enabled' => true, 'changed_by_user_id' => $owner->id])
        ->and(AuditLog::query()->where('action', 'organization.ai_enabled')->sole()->user_id)->toBe($owner->id);

    Livewire::test(EditOrganizationProfile::class)->fillForm(['settings.alert_email' => 'ops@example.test'])->call('save');

    expect(AuditLog::query()->where('action', 'like', 'organization.ai_%')->count())->toBe(1);

    Livewire::test(EditOrganizationProfile::class)->fillForm(['settings.ai.enabled' => false])->call('save');

    expect(AiAssistant::isSwitchedOnBy($this->organization->fresh()))->toBeFalse()
        ->and(AuditLog::query()->where('action', 'organization.ai_disabled')->exists())->toBeTrue();
});

it('switches AI ideas and analysis on apart from drafting, and off with it', function () {
    aiAnswers();
    switchOnAiDrafting();
    $this->organization->refresh();
    $owner = User::factory()->role(UserRole::Owner)->create();
    $this->actingAs($owner);

    Livewire::test(EditOrganizationProfile::class)
        ->assertSchemaStateSet(['settings.ai.enabled' => true, 'settings.ai.analysis' => false])
        ->assertSee('to turn a question about leads into a report')
        ->fillForm(['settings.ai.analysis' => true])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(AiAssistant::analysisIsSwitchedOnBy($this->organization->fresh()))->toBeTrue()
        ->and($this->organization->fresh()->settings['ai']['changed_by_user_id'])->toBe($owner->id)
        ->and(AuditLog::query()->where('action', 'like', 'organization.ai_%')->pluck('action')->all())->toBe(['organization.ai_analysis_enabled']);

    $this->organization->refresh();
    Livewire::test(EditOrganizationProfile::class)->fillForm(['settings.ai.enabled' => false])->assertDontSee('to turn a question about leads into a report')->call('save');

    expect(AiAssistant::isSwitchedOnBy($this->organization->fresh()))->toBeFalse()
        ->and($this->organization->fresh()->settings['ai']['analysis'])->toBeFalse()
        ->and(AuditLog::query()->where('action', 'like', 'organization.ai_%')->orderBy('id')->pluck('action')->all())->toBe(['organization.ai_analysis_enabled', 'organization.ai_disabled', 'organization.ai_analysis_disabled']);
});

it('keeps AI drafting off while this server has no AI service, and hides it from plans without it', function () {
    $this->actingAs(User::factory()->role(UserRole::Owner)->create());

    Livewire::test(EditOrganizationProfile::class)
        ->assertSee('AI drafting is not set up on this server.')
        ->assertFormFieldDisabled('settings.ai.enabled')
        ->fillForm(['settings.ai.enabled' => true])
        ->call('save');

    expect(AiAssistant::isSwitchedOnBy($this->organization->fresh()))->toBeFalse();

    aiAnswers();
    $this->organization->update(['plan' => Plan::Trial]);

    Livewire::test(EditOrganizationProfile::class)->assertDontSee('Use AI drafting');
});

it('keeps the working hours and the currency with the other settings', function () {
    $this->actingAs(User::factory()->role(UserRole::Owner)->create());
    $this->organization->update(['settings' => ['alert_email' => 'ops@example.test']]);

    Livewire::test(EditOrganizationProfile::class)
        ->assertSchemaStateSet(['settings.currency' => 'INR'])
        ->fillForm(['settings.currency' => 'AED', 'settings.working_hours' => ['days' => ['6', '1'], 'from' => '09:30', 'to' => '18:30']])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->organization->fresh())
        ->currency()->toBe('AED')
        ->workingHours()->toBe(['days' => [1, 6], 'from' => '09:30', 'to' => '18:30'])
        ->settings->alert_email->toBe('ops@example.test');
});

it('refuses working hours that are not complete', function (array $hours, array $errors) {
    $this->actingAs(User::factory()->role(UserRole::Owner)->create());

    Livewire::test(EditOrganizationProfile::class)
        ->fillForm(['settings.working_hours' => $hours])
        ->call('save')
        ->assertHasFormErrors($errors);

    expect($this->organization->fresh()->workingHours())->toBeNull();
})->with([
    'days only' => [['days' => ['1'], 'from' => null, 'to' => null], ['settings.working_hours.from', 'settings.working_hours.to']],
    'a start only' => [['days' => [], 'from' => '09:30', 'to' => null], ['settings.working_hours.days', 'settings.working_hours.to']],
    'an end only' => [['days' => [], 'from' => null, 'to' => '18:30'], ['settings.working_hours.days', 'settings.working_hours.from']],
    'not times' => [['days' => ['1'], 'from' => '9.30', 'to' => '25:00'], ['settings.working_hours.from', 'settings.working_hours.to']],
    'no time between' => [['days' => ['1'], 'from' => '09:30', 'to' => '09:30'], ['settings.working_hours.to']],
]);

it('keeps working hours an active distribution policy follows', function (bool $active, bool $removed) {
    $this->actingAs(User::factory()->role(UserRole::Owner)->create());
    $this->organization->update(['settings' => ['working_hours' => ['days' => [1, 2], 'from' => '09:30', 'to' => '18:30']]]);
    DistributionPolicy::factory()->create(['is_active' => true]);
    DistributionPolicy::factory()->withConditions(['schedule' => ['hours' => 'outside']])->create(['name' => 'Night pool', 'is_active' => $active]);

    $page = Livewire::test(EditOrganizationProfile::class)
        ->fillForm(['settings.working_hours' => ['days' => [], 'from' => null, 'to' => null]])
        ->call('save');

    $removed ? $page->assertHasNoFormErrors() : $page->assertHasErrors(['data.settings.working_hours.days' => 'The distribution policy "Night pool" follows the working hours. Change or switch it off first.']);
    expect($this->organization->fresh()->workingHours() === null)->toBe($removed);
})->with([
    'an active one' => [true, false],
    'one switched off' => [false, true],
]);

it('sets the security rules for every member and records who changed them', function () {
    $owner = User::factory()->role(UserRole::Owner)->create();
    $owner->forceFill(['app_authentication_secret' => 'JBSWY3DPEHPK3PXP'])->saveQuietly();
    User::factory()->role(UserRole::Analyst)->create();
    $this->actingAs($owner);

    Livewire::test(EditOrganizationProfile::class)
        ->assertSee('One active member has not set it up yet')
        ->fillForm(['settings.security.require_two_factor' => true, 'settings.security.session_hours' => '12'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(OrganizationSecurity::requiresTwoFactor($this->organization->fresh()))->toBeTrue()
        ->and(OrganizationSecurity::sessionHours($this->organization->fresh()))->toBe(12)
        ->and(AuditLog::query()->where('action', 'organization.security_changed')->sole())
        ->user_id->toBe($owner->id)
        ->properties->toBe([
            'from' => ['require_two_factor' => false, 'session_hours' => null],
            'to' => ['require_two_factor' => true, 'session_hours' => 12],
        ]);

    Livewire::test(EditOrganizationProfile::class)->fillForm(['settings.alert_email' => 'ops@example.test'])->call('save')->assertHasNoFormErrors();

    expect(AuditLog::query()->where('action', 'organization.security_changed')->count())->toBe(1);
});

it('asks an owner to set up two-factor authentication before requiring it of everyone', function (bool $alreadyRequired) {
    $this->organization->update(['settings' => ['security' => ['require_two_factor' => $alreadyRequired]]]);
    $this->actingAs(User::factory()->role(UserRole::Owner)->create());

    $page = Livewire::test(EditOrganizationProfile::class)->fillForm(['settings.security.require_two_factor' => true])->call('save');

    $alreadyRequired ? $page->assertHasNoFormErrors() : $page->assertHasFormErrors(['settings.security.require_two_factor' => 'Set up two-factor authentication on your own profile first.']);
})->with(['not required yet' => false, 'required already' => true]);

it('refuses a sign-in limit outside one hour to thirty days', function (string $hours) {
    $this->actingAs(User::factory()->role(UserRole::Owner)->create());

    Livewire::test(EditOrganizationProfile::class)
        ->fillForm(['settings.security.session_hours' => $hours])
        ->call('save')
        ->assertHasFormErrors(['settings.security.session_hours']);
})->with(['0', '721']);

it('counts the active members without two-factor authentication', function () {
    User::factory()->role(UserRole::Owner)->create()->forceFill(['app_authentication_secret' => 'JBSWY3DPEHPK3PXP'])->saveQuietly();
    User::factory()->role(UserRole::Analyst)->count(2)->create();
    User::factory()->role(UserRole::Analyst)->create(['is_active' => false]);
    Membership::query()->where('user_id', User::factory()->role(UserRole::Analyst)->create()->id)->update(['is_active' => false]);
    User::factory()->role(UserRole::Analyst, Organization::factory()->create())->create();

    expect(app(OrganizationSecurity::class)->membersWithoutTwoFactor($this->organization))->toBe(2);
});

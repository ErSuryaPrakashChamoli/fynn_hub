<?php

use App\Enums\Plan;
use App\Enums\UserRole;
use App\Filament\Pages\Tenancy\EditOrganizationProfile;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Ai\AiAssistant;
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

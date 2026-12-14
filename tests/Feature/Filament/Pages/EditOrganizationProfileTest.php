<?php

use App\Enums\UserRole;
use App\Filament\Pages\Tenancy\EditOrganizationProfile;
use App\Models\User;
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

    expect($this->organization->fresh()->settings)->toBe([
        'alert_email' => 'ops@example.test',
        'holidays' => ['2026-01-26', '2026-12-25'],
    ]);
});

it('refuses a holiday that is not a YYYY-MM-DD date', function () {
    $this->actingAs(User::factory()->role(UserRole::Owner)->create());

    Livewire::test(EditOrganizationProfile::class)
        ->fillForm(['settings.holidays' => ['25/12/2026']])
        ->call('save')
        ->assertHasFormErrors(['settings.holidays.0']);
});

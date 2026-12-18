<?php

use App\Enums\ImportStatus;
use App\Enums\UserRole;
use App\Filament\Pages\DataRetention;
use App\Models\Contact;
use App\Models\Lead;
use App\Models\LeadImport;
use App\Models\Organization;
use App\Models\User;
use App\Services\Privacy\PersonalDataRetention;
use App\Support\Tenancy\TenantContext;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-12-18 10:00:00');
    $this->organization->update(['name' => 'Sen Finance', 'timezone' => 'Asia/Kolkata']);
    $this->owner = User::factory()->role(UserRole::Owner)->create(['name' => 'Meera Iyer']);
    $this->actingAs($this->owner);
    $contact = Contact::factory()->create(['name' => 'Riya Sen', 'created_at' => '2024-05-01 09:00:00']);
    $this->lead = Lead::factory()->create(['contact_id' => $contact->id, 'customer_name' => 'Riya Sen', 'received_at' => '2024-05-01 09:00:00', 'last_submission_at' => null, 'lms_accepted_at' => '2024-05-01 09:00:00', 'lms_record_id' => 'LMS-77']);
});

it('shows what a period would erase, then erases from the night the owner switches it on', function () {
    Livewire::test(DataRetention::class)
        ->assertSee('Personal data is kept')
        ->assertActionHidden('switchOn')
        ->assertActionHidden('switchOff')
        ->assertActionHidden('download')
        ->callAction('setPeriod', ['months' => 12])
        ->assertNotified('Check what it would erase, then switch it on')
        ->assertSeeInOrder(['Erased after 12 months without activity', 'Not switched on', 'No activity since', '18 Dec 2025', 'What it would erase now', '2024', 'Total', '1'])
        ->assertSee('1 of these leads have no outcome from the LMS yet')
        ->mountAction('switchOn')
        ->assertMountedActionModalSee(['1 people on 1 leads', 'no activity for 12 months', 'Type "Sen Finance" to confirm'])
        ->setActionData(['confirmation' => 'sen finance'])
        ->callMountedAction()
        ->assertHasActionErrors(['confirmation'])
        ->setActionData(['confirmation' => 'Sen Finance'])
        ->callMountedAction()
        ->assertNotified('Switched on from the coming night')
        ->assertActionHidden('switchOn')
        ->assertSeeInOrder(['Switched on', '18 Dec 2026 by Meera Iyer', 'Due in the coming night']);

    $this->artisan('fynnhub:retention')->assertSuccessful();

    expect($this->lead->fresh()->customer_name)->toBeNull();
    Livewire::test(DataRetention::class)
        ->assertSee('18 Dec 2026: 1 people')
        ->assertViewHas('report', fn (array $report): bool => $report['people'] === 0)
        ->callAction('switchOff')
        ->assertNotified('Personal data is kept')
        ->assertSee('Personal data is kept');
});

it('says what else the period clears, and keeps a period chosen again', function () {
    LeadImport::factory()->create(['status' => ImportStatus::AwaitingMapping, 'created_at' => '2024-05-01 09:00:00']);

    Livewire::test(DataRetention::class)
        ->callAction('setPeriod', ['months' => 12])
        ->assertSee('0 failed spreadsheet rows, 1 uploaded files that were never imported and 0 requests')
        ->callAction('setPeriod', ['months' => 12])
        ->assertNotified('The period stays the same');
});

it('counts again after ten minutes and for another period, and for each organization by itself', function () {
    $retention = app(PersonalDataRetention::class);
    $retention->setPeriod($this->organization, 12, $this->owner);
    $shows = fn (int $people, string $countedAt): Closure => fn (?array $report): bool => $report['people'] === $people && $report['counted_at'] === $countedAt;
    Livewire::test(DataRetention::class)->assertViewHas('report', $shows(1, '15:30'))->assertSee('Counted at 15:30');
    Contact::factory()->create(['created_at' => '2025-05-01 09:00:00']);

    $this->travel(9)->minutes();
    Livewire::test(DataRetention::class)->assertViewHas('report', $shows(1, '15:30'));
    $this->travel(2)->minutes();
    Livewire::test(DataRetention::class)->assertViewHas('report', $shows(2, '15:41'));

    $this->travel(1)->minutes();
    $retention->setPeriod($this->organization, 24, $this->owner);
    Livewire::test(DataRetention::class)->assertViewHas('report', $shows(1, '15:42'));

    $other = Organization::factory()->create(['timezone' => 'Asia/Dubai']);
    $this->actingAs(User::factory()->role(UserRole::Owner, $other)->create());
    TenantContext::set($other);
    Filament::setTenant($other, isQuiet: true);
    $retention->setPeriod($other, 24, $this->owner);
    Livewire::test(DataRetention::class)->assertViewHas('report', $shows(0, '14:12'));
});

it('does not switch on a period another owner changed meanwhile', function () {
    $retention = app(PersonalDataRetention::class);
    $retention->setPeriod($this->organization, 12, $this->owner);
    $page = Livewire::test(DataRetention::class)->mountAction('switchOn')->setActionData(['confirmation' => 'Sen Finance']);
    $retention->setPeriod($this->organization, 24, $this->owner);

    $page->callMountedAction()->assertNotified('Not changed');

    expect(PersonalDataRetention::isOn($this->organization->fresh()))->toBeFalse();
});

it('downloads the leads that are due, without personal data', function () {
    app(PersonalDataRetention::class)->setPeriod($this->organization, 12, $this->owner);

    $page = Livewire::test(DataRetention::class)->callAction('download')->assertFileDownloaded('data-retention-12-months.csv');
    $csv = base64_decode($page->effects['download']['content']);

    expect($csv)->toContain('Lead,Client,Source,Received')->toContain($this->lead->reference)->toContain('01 May 2024')->toContain('LMS-77')->not->toContain('Riya');
});

it('is for owners who see every client', function () {
    expect(DataRetention::canAccess())->toBeTrue();

    TenantContext::restrictToWorkspaces([$this->lead->workspace_id]);
    expect(DataRetention::canAccess())->toBeFalse();
    TenantContext::restrictToWorkspaces(null);

    $this->actingAs(User::factory()->role(UserRole::Admin)->create());
    expect(DataRetention::canAccess())->toBeFalse();
    $this->get(DataRetention::getUrl(tenant: $this->organization))->assertForbidden();
});

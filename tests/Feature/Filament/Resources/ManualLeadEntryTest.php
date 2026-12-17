<?php

use App\Enums\ConsentPurpose;
use App\Enums\ConsentSource;
use App\Enums\ConsentStatus;
use App\Enums\LeadChannel;
use App\Enums\ReviewStatus;
use App\Enums\UserRole;
use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Resources\Leads\Pages\ListLeads;
use App\Models\AuditLog;
use App\Models\ConsentRecord;
use App\Models\Lead;
use App\Models\LeadAttribution;
use App\Models\LeadSource;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Intake\ManualLeadEntry;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\LeadSourceSeeder;
use Database\Seeders\LoanProductSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->seed([LeadSourceSeeder::class, LoanProductSeeder::class]);
    $this->direct = LeadSource::findByCode(LeadSource::Direct);
    $this->member = User::factory()->role(UserRole::Operations)->create();
    $this->actingAs($this->member);
});

/**
 * What a team member types into the "Add lead" form.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function manualLead(array $overrides = []): array
{
    return [
        'channel' => LeadChannel::Phone->value,
        'lead_source_id' => LeadSource::findByCode(LeadSource::Direct)->id,
        'name' => 'Ramesh Kulkarni',
        'mobile' => '98765 43210',
        'email' => '',
        'product' => 'home_loan',
        'amount' => '3500000',
        'city' => 'Nashik',
        'campaign' => 'Home loan mela, March 2027',
        'consent' => ManualLeadEntry::ConsentGranted,
        'consent_wording' => 'Agreed on the call to be contacted about a home loan.',
        ...$overrides,
    ];
}

it('adds a lead taken by phone through intake and opens it', function () {
    Livewire::test(ListLeads::class)
        ->callAction('enterLead', data: manualLead())
        ->assertHasNoActionErrors()
        ->assertRedirect(LeadResource::getUrl('view', ['record' => Lead::query()->sole()]));

    $lead = Lead::query()->sole();

    expect($lead)
        ->lead_source_id->toBe($this->direct->id)
        ->channel->toBe(LeadChannel::Phone)
        ->customer_name->toBe('Ramesh Kulkarni')
        ->requested_amount->toEqual(3_500_000)
        ->city->toBe('Nashik')
        ->extra->toMatchArray(['entered_by_user_id' => $this->member->id])
        ->and($lead->product->code)->toBe('home_loan')
        ->and($lead->contact->mobile)->toBe('9876543210')
        ->and(LeadAttribution::query()->sole()->campaign_name)->toBe('Home loan mela, March 2027');

    expect(ConsentRecord::query()->sole())
        ->status->toBe(ConsentStatus::Granted)
        ->source->toBe(ConsentSource::Operator)
        ->recorded_by_user_id->toBe($this->member->id)
        ->wording->toBe('Agreed on the call to be contacted about a home loan.');

    expect(AuditLog::query()->where('action', 'lead.entered')->sole())
        ->user_id->toBe($this->member->id)
        ->description->toContain($lead->reference);
});

it('records a repeat enquiry on the customer\'s open lead', function () {
    Livewire::test(ListLeads::class)->callAction('enterLead', data: manualLead());
    Livewire::test(ListLeads::class)
        ->callAction('enterLead', data: manualLead(['channel' => LeadChannel::WalkIn->value]))
        ->assertHasNoActionErrors()
        ->assertNotified('Added to the open lead '.Lead::query()->sole()->reference);

    expect(Lead::query()->sole()->submissions_count)->toBe(2);
});

it('keeps a lead out of the LMS when the customer refused contact', function () {
    Livewire::test(ListLeads::class)
        ->callAction('enterLead', data: manualLead(['consent' => ManualLeadEntry::ConsentDenied]))
        ->assertHasNoActionErrors();

    expect(Lead::query()->sole())
        ->distribution_reason->toBe('no_consent')
        ->review_status->toBe(ReviewStatus::Pending)
        ->and(ConsentRecord::query()->sole()->status)->toBe(ConsentStatus::Denied);
});

it('records no consent when the customer was not asked', function () {
    Livewire::test(ListLeads::class)
        ->callAction('enterLead', data: manualLead(['consent' => ManualLeadEntry::ConsentNotAsked]))
        ->assertHasNoActionErrors();

    expect(Lead::query()->count())->toBe(1)
        ->and(ConsentRecord::query()->count())->toBe(0);
});

it('records the customer\'s answer to marketing separately', function () {
    Livewire::test(ListLeads::class)
        ->callAction('enterLead', data: manualLead(['marketing_consent' => ManualLeadEntry::ConsentDenied, 'marketing_consent_wording' => 'Did not want offers by SMS or email.']))
        ->assertHasNoActionErrors();

    expect(ConsentRecord::query()->where('purpose', ConsentPurpose::Marketing)->sole())
        ->status->toBe(ConsentStatus::Denied)
        ->wording->toBe('Did not want offers by SMS or email.')
        ->recorded_by_user_id->toBe($this->member->id)
        ->and(ConsentRecord::query()->where('purpose', ConsentPurpose::LeadContact)->sole()->status)->toBe(ConsentStatus::Granted)
        ->and(Lead::query()->sole()->distribution_reason)->not->toBe('no_consent');
});

it('records the customer\'s answer to sharing with ad platforms separately', function () {
    Livewire::test(ListLeads::class)
        ->callAction('enterLead', data: manualLead([
            'ad_measurement_consent' => ManualLeadEntry::ConsentGranted,
            'ad_measurement_consent_wording' => 'Agreed on the call to share their progress with Google and Meta.',
        ]))
        ->assertHasNoActionErrors();

    expect(ConsentRecord::query()->where('purpose', ConsentPurpose::AdMeasurement)->sole())
        ->status->toBe(ConsentStatus::Granted)
        ->source->toBe(ConsentSource::Operator)
        ->wording->toBe('Agreed on the call to share their progress with Google and Meta.')
        ->recorded_by_user_id->toBe($this->member->id)
        ->and(ConsentRecord::query()->where('purpose', ConsentPurpose::Marketing)->count())->toBe(0);
});

it('needs a name and a valid mobile or email', function (array $overrides, array $errors) {
    Livewire::test(ListLeads::class)
        ->callAction('enterLead', data: manualLead($overrides))
        ->assertHasActionErrors($errors);

    expect(Lead::query()->count())->toBe(0);
})->with([
    'no name' => [['name' => ''], ['name' => 'required']],
    'not an Indian mobile' => [['mobile' => '5551234'], ['mobile']],
    'neither mobile nor email' => [['mobile' => '', 'email' => ''], ['mobile', 'email']],
    'no consent answer' => [['consent' => null], ['consent' => 'required']],
]);

it('accepts an email without a mobile', function () {
    Livewire::test(ListLeads::class)
        ->callAction('enterLead', data: manualLead(['mobile' => '', 'email' => 'Ramesh@Example.com']))
        ->assertHasNoActionErrors();

    expect(Lead::query()->sole()->contact->email)->toBe('ramesh@example.com');
});

it('refuses, outside the form too, a paused source, a channel that is not entered by hand, a workspace the member cannot use or an invalid mobile', function (Closure $overrides, string $field) {
    expect(fn () => app(ManualLeadEntry::class)->record(manualLead($overrides($this)), $this->member))
        ->toThrow(fn (ValidationException $exception) => expect($exception->errors())->toHaveKey($field));

    expect(Lead::query()->count())->toBe(0);
})->with([
    'a paused source' => [fn ($test) => ['lead_source_id' => tap(LeadSource::findByCode('whatsapp'))->update(['is_active' => false])->id], 'lead_source_id'],
    'a channel from an integration' => [fn () => ['channel' => LeadChannel::Facebook->value], 'channel'],
    'an archived workspace' => [fn () => ['workspace_id' => Workspace::factory()->create(['status' => 'archived'])->id], 'workspace_id'],
    'not an Indian mobile' => [fn () => ['mobile' => '5551234'], 'mobile'],
]);

it('makes a member limited to some workspaces choose one of them', function () {
    $allowed = Workspace::factory()->create();
    $hidden = Workspace::factory()->create();
    TenantContext::restrictToWorkspaces([$allowed->id]);
    $entry = app(ManualLeadEntry::class);

    foreach ([[], ['workspace_id' => $hidden->id]] as $overrides) {
        expect(fn () => $entry->record(manualLead($overrides), $this->member))
            ->toThrow(fn (ValidationException $exception) => expect($exception->errors())->toHaveKey('workspace_id'));
    }

    $entry->record(manualLead(['workspace_id' => $allowed->id]), $this->member);

    expect(Lead::query()->sole()->workspace_id)->toBe($allowed->id);
});

it('offers adding leads only to members who may bring leads in', function (UserRole $role, bool $visible) {
    $this->actingAs(User::factory()->role($role)->create());

    $page = Livewire::test(ListLeads::class);

    $visible ? $page->assertActionVisible('enterLead') : $page->assertActionHidden('enterLead');
})->with([
    'operations' => [UserRole::Operations, true],
    'admin' => [UserRole::Admin, true],
    'analyst' => [UserRole::Analyst, false],
    'integration admin' => [UserRole::IntegrationAdmin, false],
]);

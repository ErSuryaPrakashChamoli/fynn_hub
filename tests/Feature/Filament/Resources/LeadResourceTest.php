<?php

use App\Enums\AssignmentStatus;
use App\Enums\ConsentChannel;
use App\Enums\ConsentPurpose;
use App\Enums\DecisionOutcome;
use App\Enums\DeliveryStatus;
use App\Enums\DeliveryTarget;
use App\Enums\DistributionStatus;
use App\Enums\DistributionStrategy;
use App\Enums\IntegrationProvider;
use App\Enums\LmsMilestone;
use App\Enums\ReviewReason;
use App\Enums\ReviewStatus;
use App\Enums\UserRole;
use App\Filament\Resources\Leads\Pages\ListLeads;
use App\Filament\Resources\Leads\Pages\ViewLead;
use App\Filament\Resources\Leads\RelationManagers\DistributionDecisionsRelationManager;
use App\Models\AuditLog;
use App\Models\Contact;
use App\Models\DistributionPolicy;
use App\Models\Lead;
use App\Models\LmsEmployee;
use App\Models\OutboundDelivery;
use App\Models\User;
use App\Services\Consent\ConsentLedger;
use App\Services\Distribution\DistributionEngine;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

function leadWithMobile(string $mobile, array $attributes = []): Lead
{
    return Lead::factory()
        ->for(Contact::factory()->withMobile($mobile))
        ->create($attributes);
}

it('finds a lead by mobile number in any format through the blind index', function () {
    $this->actingAs(User::factory()->role(UserRole::Operations)->create());
    $match = leadWithMobile('9876543210');
    $other = leadWithMobile('9123456789');

    Livewire::test(ListLeads::class)
        ->searchTable('+91 98765-43210')
        ->assertCanSeeTableRecords([$match])
        ->assertCanNotSeeTableRecords([$other]);
});

it('finds a lead by reference, website lead ID and email', function () {
    $this->actingAs(User::factory()->role(UserRole::Analyst)->create());
    $lead = leadWithMobile('9876543210', ['website_lead_id' => 'WEB-1001']);
    $other = leadWithMobile('9123456789');

    Livewire::test(ListLeads::class)
        ->searchTable($lead->reference)
        ->assertCanSeeTableRecords([$lead])
        ->assertCanNotSeeTableRecords([$other])
        ->searchTable('WEB-1001')
        ->assertCanSeeTableRecords([$lead])
        ->assertCanNotSeeTableRecords([$other])
        ->searchTable(strtoupper($lead->contact->email))
        ->assertCanSeeTableRecords([$lead])
        ->assertCanNotSeeTableRecords([$other]);
});

it('masks contact details on the list and the lead page', function () {
    $this->actingAs(User::factory()->role(UserRole::Operations)->create());
    $lead = leadWithMobile('9876543210');

    $this->get(route('filament.admin.resources.leads.index'))
        ->assertOk()
        ->assertSee('******3210')
        ->assertDontSee('9876543210');

    $this->get(route('filament.admin.resources.leads.view', ['record' => $lead]))
        ->assertOk()
        ->assertSee('******3210')
        ->assertDontSee('9876543210')
        ->assertDontSee($lead->contact->email);
});

it('reveals contact details only after recording the reason in the audit log', function () {
    $user = User::factory()->role(UserRole::Operations)->create();
    $this->actingAs($user);
    $lead = leadWithMobile('9876543210');

    Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
        ->callAction('revealContact', data: ['reason' => 'Customer asked for a callback'])
        ->assertHasNoActionErrors()
        ->assertActionMounted('contactDetails')
        ->assertMountedActionModalSee('9876543210');

    $entry = AuditLog::query()->where('action', 'lead.contact_revealed')->sole();

    expect($entry->user_id)->toBe($user->id)
        ->and($entry->subject_id)->toBe($lead->id)
        ->and($entry->properties)->toBe(['reason' => 'Customer asked for a callback']);
});

it('requires a reason to reveal contact details', function () {
    $this->actingAs(User::factory()->role(UserRole::Operations)->create());
    $lead = leadWithMobile('9876543210');

    Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
        ->callAction('revealContact', data: ['reason' => ''])
        ->assertHasActionErrors(['reason' => 'required']);

    expect(AuditLog::query()->where('action', 'lead.contact_revealed')->exists())->toBeFalse();
});

it('does not open the contact details without a recorded reveal', function () {
    $this->actingAs(User::factory()->role(UserRole::Operations)->create());
    $lead = leadWithMobile('9876543210');

    Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
        ->mountAction('contactDetails')
        ->assertActionNotMounted()
        ->assertDontSee('9876543210');
});

it('hides the reveal action from roles without the permission', function (UserRole $role) {
    $this->actingAs(User::factory()->role($role)->create());
    $lead = leadWithMobile('9876543210');

    Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
        ->assertActionHidden('revealContact');
})->with([UserRole::Analyst, UserRole::Auditor, UserRole::IntegrationAdmin]);

it('lets operations send a lead held back by a distribution rule to the LMS', function () {
    $user = User::factory()->role(UserRole::Operations)->create();
    $this->actingAs($user);
    $lead = leadWithMobile('9876543210', [
        'distribution_status' => DistributionStatus::NotDistributable,
        'distribution_reason' => 'form_type_not_distributed',
    ]);

    Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
        ->callAction('queueForLms', data: ['note' => 'Customer confirmed interest by phone'])
        ->assertHasNoActionErrors();

    expect($lead->refresh()->distribution_status)->toBe(DistributionStatus::Pending)
        ->and($lead->deliveries()->where('target', DeliveryTarget::Lms)->count())->toBe(1)
        ->and($lead->statusChanges()->latest('id')->first()->user_id)->toBe($user->id)
        ->and(AuditLog::query()->where('action', 'lead.queued_manually')->value('properties'))->toBe(['note' => 'Customer confirmed interest by phone']);
});

it('does not offer to send a lead without a valid mobile number to the LMS', function () {
    $this->actingAs(User::factory()->role(UserRole::Operations)->create());
    $lead = Lead::factory()->for(Contact::factory()->withoutMobile())->create([
        'distribution_status' => DistributionStatus::NotDistributable,
        'distribution_reason' => 'no_valid_mobile',
    ]);

    Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
        ->assertActionHidden('queueForLms');
});

it('does not let an analyst send a lead to the LMS', function () {
    $this->actingAs(User::factory()->role(UserRole::Analyst)->create());
    $lead = leadWithMobile('9876543210', ['distribution_status' => DistributionStatus::NotDistributable]);

    Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
        ->assertActionHidden('queueForLms');
});

it('shows each assignment step with its policy version and outcome', function () {
    DistributionPolicy::factory()->openPool()->create(['name' => 'Morning pool']);
    $lead = Lead::factory()->create();
    app(DistributionEngine::class)->route($lead);

    Livewire::test(DistributionDecisionsRelationManager::class, ['ownerRecord' => $lead, 'pageClass' => ViewLead::class])
        ->assertCanSeeTableRecords($lead->distributionDecisions)
        ->assertSee('Morning pool v1')
        ->assertSee(DecisionOutcome::Pooled->getLabel());
});

it('lets operations ask the LMS to assign a lead to a chosen employee', function () {
    $this->actingAs(User::factory()->role(UserRole::Operations)->create());
    connectLms(IntegrationProvider::Simulated);
    LmsEmployee::query()->create(['lms_employee_id' => 'E-5', 'name' => 'Isha Nair']);
    $lead = Lead::factory()->delivered()->create();

    Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
        ->callAction('requestAssignment', data: ['lms_employee_id' => 'E-5'])
        ->assertHasActionErrors(['reason' => 'required']);

    Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
        ->callAction('requestAssignment', data: ['lms_employee_id' => 'E-5', 'reason' => 'Isha handled this customer last year'])
        ->assertNotified('Assignment requested');

    expect($lead->distributionDecisions()->sole())
        ->strategy->toBe(DistributionStrategy::Manual)
        ->confirmed_lms_employee_id->toBe('E-5')
        ->reason->toEndWith(': Isha handled this customer last year')
        ->and($lead->fresh()->assignment_status)->toBe(AssignmentStatus::Confirmed);
});

it('records a customer\'s withdrawal of consent from the lead page', function () {
    $this->actingAs(User::factory()->role(UserRole::Operations)->create());
    $lead = leadWithMobile('9876543210');

    Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
        ->callAction('recordConsent', ['purpose' => 'lead_contact', 'channel' => 'call', 'status' => 'withdrawn', 'note' => 'Asked us to stop calling'])
        ->assertNotified('Consent recorded');

    expect(app(ConsentLedger::class)->refuses($lead->contact, ConsentPurpose::LeadContact, ConsentChannel::Call))->toBeTrue();
});

it('corrects a flagged lead\'s mobile from the lead page so it can be approved', function () {
    $this->actingAs(User::factory()->role(UserRole::Operations)->create());
    $lead = Lead::factory()->for(Contact::factory()->withoutMobile())->create([
        'distribution_status' => DistributionStatus::NotDistributable,
        'distribution_reason' => 'no_valid_mobile',
        'review_status' => ReviewStatus::Pending,
        'review_reason' => ReviewReason::DataProblem,
    ]);

    Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
        ->callAction('correctDetails', ['mobile' => '98765 43210'])
        ->assertNotified('Details corrected')
        ->callAction('approveReview')
        ->assertNotified('Lead approved');

    expect($lead->refresh())
        ->distribution_status->toBe(DistributionStatus::Pending)
        ->and($lead->contact->mobile)->toBe('9876543210');
});

it('hides review actions from members who may not review leads', function () {
    $this->actingAs(User::factory()->role(UserRole::Analyst)->create());
    $lead = Lead::factory()->create(['review_status' => ReviewStatus::Pending, 'review_reason' => ReviewReason::LowQuality, 'distribution_status' => DistributionStatus::HeldForReview]);

    Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
        ->assertActionHidden('approveReview')
        ->assertActionHidden('rejectReview');
});

it('records sales progress from the lead page when no LMS holds the lead', function () {
    $this->actingAs(User::factory()->role(UserRole::Operations)->create());
    $lead = Lead::factory()->create(['received_at' => now()->subDay()]);

    Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
        ->callAction('recordProgress', ['milestone' => LmsMilestone::Approved->value, 'amount' => '1500000', 'note' => 'Sanction letter issued'])
        ->assertHasNoActionErrors()
        ->assertNotified('Progress recorded');

    expect($lead->refresh()->lms_milestone)->toBe(LmsMilestone::Approved)
        ->and($lead->lmsState->approved_amount)->toEqual(1_500_000);
});

it('offers recording progress only to lead managers, and only for leads no LMS holds', function (UserRole $role, Closure $lead, bool $visible) {
    $this->actingAs(User::factory()->role($role)->create());

    $page = Livewire::test(ViewLead::class, ['record' => $lead()->getRouteKey()]);

    $visible ? $page->assertActionVisible('recordProgress') : $page->assertActionHidden('recordProgress');
})->with([
    'operations, no LMS' => [UserRole::Operations, fn () => Lead::factory()->create(), true],
    'operations, delivered to the LMS' => [UserRole::Operations, fn () => Lead::factory()->delivered()->create(), false],
    'analyst' => [UserRole::Analyst, fn () => Lead::factory()->create(), false],
]);

it('erases a person\'s data from the lead page once the reference is typed, then keeps the lead read-only', function () {
    $this->actingAs(User::factory()->role(UserRole::Owner)->create());
    $lead = leadWithMobile('9876543210', ['customer_name' => 'Riya Sen']);
    $delivery = OutboundDelivery::factory()->create(['lead_id' => $lead->id, 'status' => DeliveryStatus::Failed]);

    Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
        ->callAction('erasePersonalData', ['reason' => 'Asked by email on 12 Dec', 'confirmation' => 'FH-00-000000'])
        ->assertHasActionErrors(['confirmation']);

    expect($lead->contact->fresh()->isErased())->toBeFalse();

    Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
        ->callAction('erasePersonalData', ['reason' => 'Asked by email on 12 Dec', 'confirmation' => $lead->reference])
        ->assertHasNoActionErrors()
        ->assertNotified('Personal data erased')
        ->assertRedirect();

    expect($lead->fresh())->customer_name->toBeNull()->isErased()->toBeTrue();

    Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
        ->assertSee('Personal data erased')
        ->assertDontSee('Riya Sen')
        ->assertActionHidden('erasePersonalData')
        ->assertActionHidden('revealContact')
        ->assertActionVisible('exportPersonalData');

    expect(auth()->user()->can('update', $lead->fresh()))->toBeFalse()
        ->and(auth()->user()->can('review', $lead->fresh()))->toBeFalse()
        ->and(auth()->user()->can('retry', $delivery->fresh()))->toBeFalse();
});

it('downloads a person\'s data as a file', function () {
    $this->actingAs(User::factory()->role(UserRole::Admin)->create());
    $lead = leadWithMobile('9876543210', ['customer_name' => 'Riya Sen']);

    Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
        ->callAction('exportPersonalData')
        ->assertFileDownloaded('personal-data-'.$lead->reference.'.json');

    expect(AuditLog::query()->where('action', 'contact.data_exported')->exists())->toBeTrue();
});

it('leaves privacy requests to owners and admins who see every client', function (Closure $member) {
    $lead = leadWithMobile('9876543210');
    $this->actingAs($member($lead));

    Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
        ->assertActionHidden('exportPersonalData')
        ->assertActionHidden('erasePersonalData');
})->with([
    'operations' => [fn (): User => User::factory()->role(UserRole::Operations)->create()],
    'an account manager' => [fn (): User => User::factory()->role(UserRole::AccountManager)->create()],
    'an admin limited to some clients' => [function (Lead $lead): User {
        TenantContext::restrictToWorkspaces([$lead->workspace_id]);

        return User::factory()->role(UserRole::Admin)->create();
    }],
]);

it('offers only the employees of the LMS that holds the lead for an assignment', function () {
    $this->actingAs(User::factory()->role(UserRole::Operations)->create());
    $lead = Lead::factory()->delivered()->create();
    connectLms(IntegrationProvider::Simulated);
    connectLms(IntegrationProvider::Simulated, ['workspace_id' => $lead->workspace_id]);
    LmsEmployee::query()->create(['lms_employee_id' => '7', 'name' => 'Ravi of the agency']);
    LmsEmployee::query()->create(['lms_scope' => $lead->workspace_id, 'lms_employee_id' => '7', 'name' => 'Priya of the client']);
    LmsEmployee::query()->create(['lms_scope' => $lead->workspace_id, 'lms_employee_id' => '8', 'name' => 'Only at the client']);

    Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
        ->callAction('requestAssignment', data: ['lms_employee_id' => '8', 'reason' => 'Knows this customer'])
        ->assertHasActionErrors(['lms_employee_id']);

    Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
        ->callAction('requestAssignment', data: ['lms_employee_id' => '7', 'reason' => 'Knows this customer'])
        ->assertHasNoActionErrors();

    expect($lead->distributionDecisions()->sole()->requested_employee_name)->toBe('Ravi of the agency');

    $lead->forceFill(['lms_scope' => $lead->workspace_id, 'assignment_status' => null])->save();

    Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
        ->callAction('requestAssignment', data: ['lms_employee_id' => '7', 'reason' => 'Knows this customer'])
        ->assertHasNoActionErrors();

    expect($lead->distributionDecisions()->latest('id')->first()->requested_employee_name)->toBe('Priya of the client');
});
